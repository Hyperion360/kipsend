<?php // app/src/Ops/Blocklists.php
namespace App\Ops;
use App\Dns\{Records, Resolver};
use Kip\Database;

/**
 * Asks the public blocklists whether our sending address is listed. A list
 * answers an A query on "<reversed ip>.<zone>": no such name means clear, an
 * address in 127.0.0.0/8 means listed (the last bytes say why). Anything else,
 * a timeout, a SERVFAIL, an answer outside 127/8, or a list's own "your query
 * was refused" code, is unknown and is never treated as listed.
 */
final class Blocklists
{
    public const DEFAULT_ZONES = ['b.barracudacentral.org', 'bl.spamcop.net', 'dnsbl.dronebl.org', 'psbl.surriel.com'];
    public const RUNBOOK = 'docs/blocklist-runbook.md';
    public const SPAMHAUS_ZONE = 'zen.dq.spamhaus.net';
    /** Where to ask for removal. Left blank where we are not sure of the address. */
    public const DEFAULT_REMOVAL_URLS = [
        'b.barracudacentral.org' => 'https://www.barracudacentral.org/rbl/removal-request',
        'bl.spamcop.net' => 'https://www.spamcop.net/bl.shtml',
        'dnsbl.dronebl.org' => 'https://dronebl.org/lookup',
        'psbl.surriel.com' => 'https://psbl.org/remove',
        self::SPAMHAUS_ZONE => 'https://check.spamhaus.org/',
    ];
    private const SPAMHAUS_CODES = [
        '127.0.0.2' => 'Spamhaus SBL: a known spam source or spam operation',
        '127.0.0.3' => 'Spamhaus SBL CSS: spam sent from this address',
        '127.0.0.4' => 'Spamhaus XBL: this address looks infected or exploited',
        '127.0.0.9' => 'Spamhaus DROP: a hijacked or criminal network range',
        '127.0.0.10' => 'Spamhaus PBL (ISP): this range should not send mail directly',
        '127.0.0.11' => 'Spamhaus PBL (Spamhaus): this range should not send mail directly',
    ];
    private const DRONEBL_CODES = [
        '127.0.0.3' => 'DroneBL: IRC drone', '127.0.0.5' => 'DroneBL: bottler', '127.0.0.6' => 'DroneBL: unknown spambot',
        '127.0.0.7' => 'DroneBL: DDoS drone', '127.0.0.8' => 'DroneBL: open SOCKS proxy', '127.0.0.9' => 'DroneBL: open HTTP proxy',
        '127.0.0.13' => 'DroneBL: brute force attacker', '127.0.0.15' => 'DroneBL: compromised router', '127.0.0.19' => 'DroneBL: abused VPN',
    ];

    private Settings $settings;
    /** @var \Closure(): int */
    private \Closure $clock;

    /**
     * @param list<string> $zones query zones; the Spamhaus one is added when a key is given
     * @param array<string,string> $removalUrls zone => removal page, merged over the defaults
     */
    public function __construct(
        private Database $db,
        private Resolver $dns,
        private Alerts $alerts,
        private string $serverIp,
        private array $zones = self::DEFAULT_ZONES,
        private string $dqsKey = '',
        private array $removalUrls = [],
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : time(...);
        $this->settings = new Settings($db);
    }

    public function usesSpamhaus(): bool { return $this->dqsKey !== ''; }

    /**
     * @param bool $onlyListed re-check just the lists that currently list us (the hourly job)
     * @param ?int $until start no lookup from this clock time on; lists left out are not in the result
     * @return array<string, array{status:string,code:?string,reason:?string}> keyed by display zone; status is listed, clear or unknown
     */
    public function check(bool $onlyListed = false, ?int $until = null): array
    {
        if ($this->serverIp === '') throw new \RuntimeException('server_ip is not set, so there is no address to look up');
        $reversed = self::reverseIp($this->serverIp);
        $listedNow = array_column($this->db->all('SELECT zone FROM blocklist_checks WHERE listed = 1'), 'zone');
        $zones = $this->queryZones();
        // Longest unasked first (never asked sorts before any time), so a cut-short run does not leave the same ones behind.
        $asked = array_column($this->db->all('SELECT zone, checked_at FROM blocklist_checks'), 'checked_at', 'zone');
        uksort($zones, fn (string $a, string $b): int => ($asked[$a] ?? '') <=> ($asked[$b] ?? ''));
        $out = [];
        foreach ($zones as $display => $query) {
            if ($onlyListed && !in_array($display, $listedNow, true)) continue;
            if ($until !== null && ($this->clock)() >= $until) break;
            $out[$display] = $this->one($display, $reversed . '.' . $query);
        }
        return $out;
    }

    public function zoneCount(): int { return count($this->queryZones()); }

    /** @return array<string,string> display name => zone to query (the key never leaves this map) */
    private function queryZones(): array
    {
        $z = [];
        foreach ($this->zones as $zone) $z[$zone] = $zone;
        if ($this->usesSpamhaus()) $z[self::SPAMHAUS_ZONE] = $this->dqsKey . '.' . self::SPAMHAUS_ZONE;
        return $z;
    }

    /** @return array{status:string,code:?string,reason:?string} */
    private function one(string $zone, string $name): array
    {
        $r = $this->dns->query($name, 'A');
        $now = ($this->clock)();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $prev = $this->db->one('SELECT * FROM blocklist_checks WHERE zone = ?', [$zone]);

        if (Resolver::isAbsent($r['status'])) return $this->clear($zone, $stamp, $prev);

        $code = $r['status'] === Resolver::OK ? ($r['records'][0] ?? null) : null;
        // Spamhaus signals a refused query (open resolver, bad key) as 127.255.255.x: not a listing.
        if ($code === null || !str_starts_with($code, '127.') || str_starts_with($code, '127.255.255.')) {
            $why = $code !== null && str_starts_with($code, '127.255.255.') ? 'the list refused the query (check the key or use your own resolver)' : $r['status'];
            return $this->unknown($zone, $stamp, $prev, $why);
        }

        $reason = self::reason($zone, $code);
        $first = ($prev !== null && (int) $prev['listed'] === 1 && $prev['first_seen_listed'] !== null) ? $prev['first_seen_listed'] : $stamp;
        $this->save($zone, 1, $code, $reason, null, $stamp, $first);
        // Alerts only speaks on a change and once a day, so calling it every run is safe.
        $this->alerts->report("blocklist:$zone", Alerts::FAIL, "Our server address is on the $zone blocklist", $this->listingText($zone, $reason, $code));
        return ['status' => 'listed', 'code' => $code, 'reason' => $reason];
    }

    private function clear(string $zone, string $stamp, ?array $prev): array
    {
        $this->save($zone, 0, null, null, null, $stamp, null);
        $this->alerts->report("blocklist:$zone", Alerts::OK, "Blocklist $zone", "Our server address is no longer on the $zone blocklist.");
        return ['status' => 'clear', 'code' => null, 'reason' => null];
    }

    private function unknown(string $zone, string $stamp, ?array $prev, string $why): array
    {
        if ($prev === null) {
            $this->save($zone, 0, null, null, $why, $stamp, null);
        } else {
            $this->db->query('UPDATE blocklist_checks SET error = ?, checked_at = ? WHERE zone = ?', [$why, $stamp, $zone]);
        }
        return ['status' => 'unknown', 'code' => null, 'reason' => $why];
    }

    /** @param array{listed:mixed,error:?string} $row a blocklist_checks row: listed, unknown (no answer) or clear */
    public static function state(array $row): string
    {
        return (int) $row['listed'] === 1 ? 'listed' : ($row['error'] !== null ? 'unknown' : 'clear');
    }

    private function save(string $zone, int $listed, ?string $code, ?string $reason, ?string $error, string $stamp, ?string $first): void
    {
        $this->db->query(
            'INSERT INTO blocklist_checks (zone, listed, return_code, reason, error, checked_at, first_seen_listed) VALUES (?,?,?,?,?,?,?)
             ON CONFLICT(zone) DO UPDATE SET listed = excluded.listed, return_code = excluded.return_code, reason = excluded.reason,
               error = excluded.error, checked_at = excluded.checked_at, first_seen_listed = excluded.first_seen_listed',
            [$zone, $listed, $code, $reason, $error, $stamp, $first]
        );
    }

    private function listingText(string $zone, string $reason, string $code): string
    {
        $url = $this->removalUrls[$zone] ?? self::DEFAULT_REMOVAL_URLS[$zone] ?? '';
        $where = $url !== '' ? "Ask for removal here: $url" : "Removal: see the list operator's site for how to ask.";
        return "The server address {$this->serverIp} is listed on $zone.\nWhy: $reason (answer $code).\n$where\n\n"
            . "Next steps:\n"
            . "1. Look at recent bounces and spam reports. Find what caused it before asking for removal.\n"
            . "2. Check that reverse DNS, SPF and DKIM still pass (kipsend server:check).\n"
            . "3. Make sure no API key is sending something it should not. Pause it if so.\n"
            . "4. Only then ask for removal. A request without a fix gets listed again.\n"
            . "5. Sending to the big mailbox providers may be slowed or paused until this clears.\n\n"
            . 'Full walkthrough: ' . self::RUNBOOK . '. Check the current state any time with: kipsend blocklist:status';
    }

    public static function reason(string $zone, string $code): string
    {
        $known = match (true) {
            $zone === self::SPAMHAUS_ZONE => self::SPAMHAUS_CODES[$code] ?? null,
            $zone === 'dnsbl.dronebl.org' => self::DRONEBL_CODES[$code] ?? null,
            $zone === 'b.barracudacentral.org' => $code === '127.0.0.2' ? 'Barracuda: poor reputation for spam' : null,
            $zone === 'bl.spamcop.net' => $code === '127.0.0.2' ? 'SpamCop: spam reported from this address' : null,
            $zone === 'psbl.surriel.com' => $code === '127.0.0.2' ? 'Passive Spam Block List: this address was seen sending spam' : null,
            default => null,
        };
        return $known ?? "Listed (answer $code)";
    }

    public static function reverseIp(string $ip): string
    {
        // IPv6 lists use a different name format; the zones we ship are IPv4-only.
        if (str_contains($ip, ':')) {
            $name = Records::reverseName($ip);
            return substr($name, 0, -strlen('.ip6.arpa'));
        }
        return implode('.', array_reverse(explode('.', $ip)));
    }
}
