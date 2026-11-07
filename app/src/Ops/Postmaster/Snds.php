<?php // app/src/Ops/Postmaster/Snds.php
namespace App\Ops\Postmaster;
use App\Ops\Alerts;
use Kip\Database;

/**
 * Pulls Microsoft's Smart Network Data Services feed for our sending IPs:
 * how much mail Microsoft saw, its filter verdict (GREEN, YELLOW or RED),
 * the complaint rate and spam-trap hits. Alerts on RED, YELLOW, or any trap hit.
 *
 * Off unless KIPSEND_SNDS_KEY is set (the "automated data access" key the
 * owner enables once in the SNDS portal). Each IP is stored under the
 * postmaster_stats domain column, the filter result under domain_reputation.
 */
final class Snds
{
    // Unconfirmed against Microsoft's current docs (the docs page was unreachable); matches the long-published feed.
    public const DATA_URL = 'https://sendersupport.olc.protection.outlook.com/snds/data.aspx';
    // The feed has no header row. If it ever has one, names below are matched instead of positions.
    public const COLUMNS = [
        'ip', 'activity start', 'activity end', 'rcpt commands', 'data commands', 'message recipients', 'filter result',
        'complaint rate', 'trap period start', 'trap period end', 'trap hits', 'sample helo', 'jmr sender', 'comments',
    ];

    /** @var \Closure */
    private \Closure $http;
    /** @var \Closure(): int */
    private \Closure $clock;
    private StatsStore $store;

    /** @param callable $http (method, url, headers, body, timeout) => ['status','body','error'] */
    public function __construct(private Database $db, private Alerts $alerts, callable $http, private string $key, ?callable $clock = null)
    {
        $this->http = \Closure::fromCallable($http);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : time(...);
        $this->store = new StatsStore($db, $this->clock);
    }

    public function configured(): bool { return $this->key !== ''; }

    public function run(): string
    {
        if (!$this->configured()) return 'skipped: not configured';
        $r = ($this->http)('GET', self::DATA_URL . '?key=' . rawurlencode($this->key), ['Accept: text/csv'], null, 20);
        if ($r['error'] !== null) throw new \RuntimeException($r['error']);
        if (in_array($r['status'], [401, 403], true)) throw new \RuntimeException('Microsoft rejected the SNDS key (HTTP ' . $r['status'] . '). Check KIPSEND_SNDS_KEY.');
        if ($r['status'] === 404 || ($r['status'] === 200 && trim($r['body']) === '')) return 'no data yet';
        if ($r['status'] !== 200) throw new \RuntimeException('SNDS answered HTTP ' . $r['status']);

        $rows = self::parse($r['body']);
        $latest = [];
        foreach ($rows as $row) {
            $day = self::day($row['activity end'] ?? '', ($this->clock)());
            $trap = (int) ($row['trap hits'] ?? 0);
            $this->store->save('snds', $row['ip'], $day, [
                'spam_rate' => self::rate($row['complaint rate'] ?? ''),
                'domain_reputation' => strtoupper(trim($row['filter result'] ?? '')) ?: null,
            ], $row + ['trap hits' => $trap]);
            if (!isset($latest[$row['ip']]) || $day >= $latest[$row['ip']][0]) $latest[$row['ip']] = [$day, $row, $trap];
        }
        foreach ($latest as $ip => [$day, $row, $trap]) $this->alert($ip, $row, $trap);
        return count($rows) . ' IP rows stored';
    }

    /** @return list<array<string,string>> rows keyed by COLUMNS names, rows without an IP skipped */
    public static function parse(string $csv): array
    {
        $names = self::COLUMNS;
        $out = [];
        foreach (preg_split('/\r\n|\n|\r/', trim($csv)) ?: [] as $i => $line) {
            if (trim($line) === '') continue;
            $cells = array_map('trim', str_getcsv($line, ',', '"', ''));
            if (filter_var($cells[0], FILTER_VALIDATE_IP) === false) {
                // A header row: match by name from here on.
                if ($i === 0) $names = array_map(fn($c) => strtolower($c), $cells);
                continue;
            }
            $row = [];
            foreach ($cells as $n => $c) $row[$names[$n] ?? "extra $n"] = $c;
            $row['ip'] = $cells[0];
            $out[] = $row;
        }
        return $out;
    }

    /** @param array<string,string> $row */
    private function alert(string $ip, array $row, int $trap): void
    {
        $filter = strtoupper(trim($row['filter result'] ?? ''));
        $state = Alerts::OK;
        if ($filter === 'RED' || $trap > 0) $state = Alerts::FAIL;
        elseif ($filter === 'YELLOW') $state = Alerts::WARN;
        $facts = "Microsoft sees $ip as " . ($filter !== '' ? $filter : 'unrated') . '. Spam trap hits: ' . $trap
            . '. Complaint rate: ' . (($row['complaint rate'] ?? '') !== '' ? $row['complaint rate'] : 'no data') . '.';
        $detail = $state === Alerts::OK ? $facts
            : "$facts\nOutlook and Hotmail may filter our mail to junk or refuse it.\n"
              . 'A trap hit means we mailed an address that should never get mail: check where the recipient list came from. See docs/blocklist-runbook.md, Diagnose First.';
        $this->alerts->report("postmaster:snds:$ip", $state, "Microsoft reputation for $ip", $detail);
    }

    /** "< 0.1%" and "0.5%" to a fraction. The "less than" sign is dropped; the number stays an upper bound. */
    private static function rate(string $s): ?float
    {
        $n = trim(str_replace(['<', '>', '%', ' '], '', $s));
        return is_numeric($n) ? (float) $n / 100 : null;
    }

    private static function day(string $stamp, int $now): string
    {
        $t = $stamp !== '' ? strtotime($stamp . ' UTC') : false;
        return gmdate('Y-m-d', $t === false ? $now : $t);
    }
}
