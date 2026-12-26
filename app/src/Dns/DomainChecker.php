<?php // app/src/Dns/DomainChecker.php
namespace App\Dns;

use App\Mail\MtaSts;

/**
 * The per-domain DNS checks: DKIM, SPF, bounce MX, DMARC, alignment and, when switched on, MTA-STS.
 * A failed lookup (timeout, broken resolver) is always 'unknown', never 'fail':
 * a flaky resolver must not look like a broken record.
 */
final class DomainChecker
{
    private const SPF_LOOKUP_LIMIT = 10;
    private const SPF_DEPTH_LIMIT = 10;

    public function __construct(
        private Resolver $dns,
        private string $serverIp,
        private string $heloName,
        private \App\Provider\ProviderConfig $provider = new \App\Provider\ProviderConfig(),
        private ?string $mtaStsMode = null,
    ) {}

    /**
     * @param array{name: string, bounce_domain: string} $domain
     * @param list<array{selector: string, public_key: string, status: string}> $keys the domain's dkim_keys rows
     * @return list<CheckResult>
     */
    public function check(array $domain, array $keys): array
    {
        $name = strtolower($domain['name']);
        $bounce = strtolower($domain['bounce_domain']);
        $out = [];
        $signing = null;
        $next = null;
        foreach ($keys as $k) {
            if ($k['status'] === 'active') $signing = $k;
            elseif ($k['status'] === 'pending') $next = $k;
        }
        // Until a key is active, the pending one is what the domain is waiting to sign with.
        $primary = $signing ?? $next;
        $relay = $this->provider->isRelay();
        if ($relay) {
            // Azure and SES sign with their own keys, so the local OpenDKIM key says nothing about delivery.
            $out[] = new CheckResult('dkim', CheckResult::PASS, $this->provider->name === 'acs'
                ? 'Not needed with Azure for the local OpenDKIM key. Publish the DKIM records the Azure portal shows for ' . $name . ' during custom domain verification; kipsend cannot check them.'
                : 'Not needed with SES for the local OpenDKIM key. Publish the three Easy DKIM CNAME records SES shows for ' . $name . '; kipsend cannot check them.');
        } else $out[] = $primary === null
            ? new CheckResult('dkim', CheckResult::FAIL, 'No DKIM key has been generated for this domain yet.', 'Run: kipsend dkim:generate ' . $name)
            : $this->dkim('dkim', $name, $primary);
        if (!$relay && $signing !== null && $next !== null) $out[] = $this->dkim('dkim_next', $name, $next);
        $out[] = $this->spf($name);
        // Receivers evaluate SPF on the envelope sender, which is the bounce domain.
        if ($relay) {
            // With a relay provider, bounces return to the provider, so neither record is ours to check.
            $note = $this->provider->name === 'acs'
                ? 'Not needed with Azure: bounces return to Azure, which owns the bounce address for your verified domain.'
                : 'Not needed with SES: bounces return to Amazon, unless you set a custom MAIL FROM domain in SES.';
            $out[] = new CheckResult('spf_bounce', CheckResult::PASS, $note);
            $out[] = new CheckResult('bounce_mx', CheckResult::PASS, $note);
        } else {
            $out[] = $this->spf($bounce, 'spf_bounce');
            $out[] = $this->bounceMx($bounce);
        }
        $out[] = $this->dmarc($name, $bounce);
        $out[] = $this->alignment($name, $bounce);
        if (MtaSts::enabled($this->mtaStsMode, $this->provider) && $this->serverIp !== '' && $this->heloName !== '') {
            $out[] = $this->mtaSts($bounce);
        }
        return $out;
    }

    /** False behind a relay, which signs with keys of its own. */
    public function signsLocally(): bool { return !$this->provider->isRelay(); }

    /** @param array{selector: string, public_key: string} $key */
    private function dkim(string $check, string $domain, array $key): CheckResult
    {
        $host = $key['selector'] . '._domainkey.' . $domain;
        $expected = DkimKeys::txtValue($key['public_key']);
        $r = $this->dns->query($host, 'TXT');
        if (Resolver::failed($r['status'])) return $this->unknown($check, $host);
        $published = [];
        foreach ($r['records'] as $txt) {
            $tags = DmarcPolicy::tags($txt);
            if (isset($tags['p']) || strcasecmp($tags['v'] ?? '', 'DKIM1') === 0) $published[] = $tags;
        }
        if ($published === []) {
            return new CheckResult($check, CheckResult::FAIL, "No DKIM record found at $host.", $expected);
        }
        $want = preg_replace('/\s+/', '', $key['public_key']);
        foreach ($published as $tags) {
            // Only the key is compared: spacing, tag order and split strings do not matter.
            if (preg_replace('/\s+/', '', $tags['p'] ?? '') === $want) {
                return new CheckResult($check, CheckResult::PASS, "DKIM record at $host matches the key.");
            }
        }
        $empty = ($published[0]['p'] ?? '') === '';
        return new CheckResult($check, CheckResult::FAIL, $empty
            ? "The DKIM record at $host has an empty key (it was revoked)."
            : "A DKIM record exists at $host, but its key is different from ours.", $expected);
    }

    private function spf(string $domain, string $check = 'spf'): CheckResult
    {
        $ip = $this->serverIp;
        $r = $this->dns->query($domain, 'TXT');
        if (Resolver::failed($r['status'])) return $this->unknown($check, $domain);
        $records = self::spfRecords($r['records']);
        $relay = $this->provider->isRelay();
        $ours = $relay ? 'include:' . $this->providerIncludeHost() : (str_contains($ip, ':') ? 'ip6:' : 'ip4:') . $ip;
        $who = $relay ? $this->provider->label() : 'this server';
        $whoIp = $relay ? $this->provider->label() : "this server ($ip)";
        if ($records === []) {
            return new CheckResult($check, CheckResult::FAIL, "$domain has no SPF record.", $relay ? "v=spf1 $ours ~all" : "v=spf1 $ours -all");
        }
        if (count($records) > 1) {
            // Two SPF records make every check a permanent error (RFC 7208, section 4.5).
            $terms = [];
            foreach ($records as $rec) {
                foreach (preg_split('/\s+/', trim($rec)) as $i => $t) {
                    if ($i === 0 || preg_match('/^[-+~?]?all$/i', $t)) continue;
                    $terms[$t] = true;
                }
            }
            $terms = array_keys($terms);
            if (!in_array($ours, $terms, true)) array_unshift($terms, $ours);
            return new CheckResult($check, CheckResult::FAIL, "$domain has " . count($records) . ' SPF records; there must be exactly one.', 'v=spf1 ' . implode(' ', $terms) . ' ~all');
        }

        $ctx = ['lookups' => 0, 'found' => false, 'incomplete' => false, 'deep' => false, 'seen' => [], 'broken' => []];
        $all = $this->walkSpf($domain, $records[0], 0, $ctx);
        $fixed = preg_replace('/^v=spf1\s*/i', "v=spf1 $ours ", trim($records[0]));
        if (!$ctx['found']) {
            if ($ctx['incomplete']) return $this->unknown($check, $domain, 'An include could not be looked up, so the SPF record could not be fully checked.');
            return new CheckResult($check, CheckResult::FAIL, "The SPF record for $domain does not allow $whoIp.", rtrim($fixed));
        }
        if ($ctx['lookups'] > self::SPF_LOOKUP_LIMIT || $ctx['deep']) {
            return new CheckResult($check, CheckResult::WARN, "The SPF record needs {$ctx['lookups']} DNS lookups; the limit is 10. Receivers may reject it. Remove includes you no longer use.");
        }
        if ($ctx['broken'] !== []) {
            return new CheckResult($check, CheckResult::WARN, 'The SPF record includes ' . $ctx['broken'][0] . ', which has no SPF record. Receivers treat that as an error.');
        }
        if ($all === null || !in_array($all, ['-', '~'], true)) {
            return new CheckResult($check, CheckResult::WARN, "The SPF record allows $who but does not end in -all or ~all, so it does not tell receivers what to do with other senders.", rtrim($records[0]) . ' ~all');
        }
        return new CheckResult($check, CheckResult::PASS, "The SPF record for $domain allows $who.");
    }

    /**
     * Walks one SPF record: counts DNS-lookup terms across the whole tree and
     * notes whether the server IP is authorized. A cycle is skipped, and the
     * depth is capped, so a hostile record cannot loop the checker.
     * Returns the qualifier of the record's `all` term (following redirect).
     *
     * @param array<string, mixed> $ctx
     */
    private function walkSpf(string $domain, string $record, int $depth, array &$ctx): ?string
    {
        $ctx['seen'][$domain] = true;
        $all = null;
        $redirect = null;
        $terms = preg_split('/\s+/', trim($record));
        foreach (array_slice($terms, 1) as $term) {
            if (!preg_match('/^([-+~?]?)([a-z0-9]+)([:=\/].*)?$/i', $term, $m)) continue;
            $q = $m[1];
            $mech = strtolower($m[2]);
            $arg = $m[3] ?? '';
            $allows = ($q === '' || $q === '+');
            $local = $allows && !$this->provider->isRelay(); // with SES, this server's own address no longer sends the mail
            switch ($mech) {
                case 'all':
                    $all = $q === '' ? '+' : $q;
                    break;
                case 'ip4':
                case 'ip6':
                    if ($local && !$ctx['found'] && str_starts_with($arg, ':') && self::ipInNet($this->serverIp, substr($arg, 1))) $ctx['found'] = true;
                    break;
                case 'a':
                case 'mx':
                    $ctx['lookups']++;
                    if ($local && !$ctx['found']) {
                        [$host, $cidr] = self::hostAndCidr($arg, $domain, str_contains($this->serverIp, ':'));
                        if ($this->hostMatches($mech, $host, $cidr, $ctx)) $ctx['found'] = true;
                    }
                    break;
                case 'include':
                    $ctx['lookups']++;
                    if ($allows && $this->provider->isRelay() && strcasecmp($arg, ':' . $this->providerIncludeHost()) === 0) $ctx['found'] = true; // the provider's own record is not ours to audit
                    elseif (str_starts_with($arg, ':')) $this->walkInclude(strtolower(substr($arg, 1)), $depth + 1, $ctx, $allows);
                    break;
                case 'redirect':
                    $ctx['lookups']++;
                    if (str_starts_with($arg, '=')) $redirect = strtolower(substr($arg, 1));
                    break;
                case 'ptr':
                case 'exists':
                    $ctx['lookups']++; // counted, never evaluated: both are slow and discouraged
                    break;
            }
        }
        if ($redirect !== null) {
            $target = $this->walkInclude($redirect, $depth + 1, $ctx, true);
            if ($all === null) $all = $target;
        }
        return $all;
    }

    /** @param array<string, mixed> $ctx */
    private function walkInclude(string $domain, int $depth, array &$ctx, bool $allows): ?string
    {
        if ($depth > self::SPF_DEPTH_LIMIT) { $ctx['deep'] = true; return null; }
        if (isset($ctx['seen'][$domain])) return null;
        $r = $this->dns->query($domain, 'TXT');
        if (Resolver::failed($r['status'])) { $ctx['incomplete'] = true; return null; }
        $records = self::spfRecords($r['records']);
        if ($records === []) { $ctx['broken'][] = $domain; return null; }
        // An include that only carries a "-all" must not deny the outer record, and a
        // sub-record's own "all" is not ours; only the found flag flows back up.
        $before = $ctx['found'];
        $all = $this->walkSpf($domain, $records[0], $depth, $ctx);
        if (!$allows && !$before) $ctx['found'] = false;
        return $all;
    }

    /** @param array<string, mixed> $ctx */
    private function hostMatches(string $mech, string $host, ?int $cidr, array &$ctx): bool
    {
        $v6 = str_contains($this->serverIp, ':');
        $hosts = [$host];
        if ($mech === 'mx') {
            $mx = $this->dns->query($host, 'MX');
            if (Resolver::failed($mx['status'])) { $ctx['incomplete'] = true; return false; }
            $hosts = array_slice(array_map(fn($m) => self::lastToken($m), $mx['records']), 0, 10);
        }
        foreach ($hosts as $h) {
            $a = $this->dns->query($h, $v6 ? 'AAAA' : 'A');
            if (Resolver::failed($a['status'])) { $ctx['incomplete'] = true; continue; }
            foreach ($a['records'] as $addr) {
                if (self::ipInNet($this->serverIp, $cidr === null ? $addr : "$addr/$cidr")) return true;
            }
        }
        return false;
    }

    /** The SPF include that belongs to the relay provider itself; only called when isRelay(). */
    private function providerIncludeHost(): string
    {
        return $this->provider->name === 'acs' ? 'spf.protection.outlook.com' : 'amazonses.com';
    }

    private function bounceMx(string $bounce): CheckResult
    {
        $host = $this->heloName;
        $expected = "$bounce. MX 10 $host.";
        $mx = $this->dns->query($bounce, 'MX');
        if (Resolver::failed($mx['status'])) return $this->unknown('bounce_mx', $bounce);
        $hosts = array_map(fn($m) => rtrim(strtolower(self::lastToken($m)), '.'), $mx['records']);
        if ($hosts === []) {
            return new CheckResult('bounce_mx', CheckResult::FAIL, "$bounce has no MX record, so bounces cannot reach this server.", $expected);
        }
        if (!in_array(rtrim(strtolower($host), '.'), $hosts, true)) {
            return new CheckResult('bounce_mx', CheckResult::FAIL, "The MX for $bounce points to " . $hosts[0] . ", not to this server ($host).", $expected);
        }
        $a = $this->dns->query($host, str_contains($this->serverIp, ':') ? 'AAAA' : 'A');
        if (Resolver::failed($a['status'])) return $this->unknown('bounce_mx', $host);
        if (!$this->hasIp($a['records'])) {
            $type = str_contains($this->serverIp, ':') ? 'AAAA' : 'A';
            return new CheckResult('bounce_mx', CheckResult::FAIL, "$host does not resolve to this server's address ({$this->serverIp}).", "$host. $type {$this->serverIp}");
        }
        return new CheckResult('bounce_mx', CheckResult::PASS, "Bounces for $bounce reach this server.");
    }

    private function dmarc(string $domain, string $bounce): CheckResult
    {
        $suggest = DmarcPolicy::suggest(DmarcPolicy::reportAddress($domain, $bounce, $this->provider->isRelay()));
        foreach ([$domain, ...DmarcPolicy::parents($domain)] as $name) {
            $host = '_dmarc.' . $name;
            $r = $this->dns->query($host, 'TXT');
            if (Resolver::failed($r['status'])) return $this->unknown('dmarc', $host);
            foreach ($r['records'] as $txt) {
                $tags = DmarcPolicy::tags($txt);
                if (strcasecmp($tags['v'] ?? '', 'DMARC1') !== 0) continue;
                // The first DMARC record settles it, usable or not: receivers look no further.
                $p = strtolower($tags['p'] ?? '');
                $sp = isset($tags['sp']) ? strtolower($tags['sp']) : null;
                if (!DmarcPolicy::isPolicy($p) || ($sp !== null && !DmarcPolicy::isPolicy($sp))) {
                    return new CheckResult('dmarc', CheckResult::WARN, DmarcPolicy::hasReportUri($tags['rua'] ?? '')
                        ? "The DMARC record at $host has a missing or invalid policy, so receivers only monitor (as p=none). Use none, quarantine or reject."
                        : "The DMARC record at $host is invalid (missing or unknown policy), so receivers ignore it. Use none, quarantine or reject.", $suggest);
                }
                if ($name === $domain) {
                    if ($p === 'none') {
                        return new CheckResult('dmarc', CheckResult::WARN, 'DMARC is in monitor-only mode (p=none). Move to quarantine once reports look clean.', preg_replace('/\bp=none\b/i', 'p=quarantine', $txt));
                    }
                    return new CheckResult('dmarc', CheckResult::PASS, "DMARC policy is $p.");
                }
                $effective = $sp ?? $p;
                if ($effective === 'none') {
                    return new CheckResult('dmarc', CheckResult::WARN, "No record of its own; the one at $host applies and only monitors (none). Publish a record for $domain.", $suggest);
                }
                return new CheckResult('dmarc', CheckResult::PASS, "Covered by $host: policy is $effective.");
            }
        }
        return new CheckResult('dmarc', CheckResult::WARN, "No valid DMARC record at _dmarc.$domain or its parents. It is recommended, not required.", $suggest);
    }

    private function alignment(string $from, string $bounce): CheckResult
    {
        // Relaxed SPF alignment: the bounce domain must be the From domain or live under it.
        if ($bounce === $from || str_ends_with($bounce, '.' . $from)) {
            return new CheckResult('alignment', CheckResult::PASS, 'The bounce domain is aligned with the From domain.');
        }
        return new CheckResult('alignment', CheckResult::WARN, "The bounce domain $bounce is not under $from, so SPF will not count toward DMARC. Use a name like bounces.$from.");
    }

    /** A problem is only a warning: MTA-STS is optional, and mail still flows without it. */
    private function mtaSts(string $bounce): CheckResult
    {
        $name = '_mta-sts.' . $bounce;
        $expected = MtaSts::txtValue($this->mtaStsMode, $this->heloName);
        $r = $this->dns->query($name, 'TXT');
        if (Resolver::failed($r['status'])) return $this->unknown('mta_sts', $name);
        // RFC 8461 section 3.1: only strings opening with v=STSv1; count, and more than one means no policy.
        $records = array_values(array_filter($r['records'], fn($t) => (bool) preg_match('/^v=STSv1[ \t]*;/', $t)));
        if (count($records) !== 1) {
            return new CheckResult('mta_sts', CheckResult::WARN, $records === []
                ? "No MTA-STS record found at $name."
                : "$name has " . count($records) . ' MTA-STS records, so senders ignore them all. Keep exactly one.', $expected);
        }
        if (!preg_match('/;[ \t]*id=' . MtaSts::id($this->mtaStsMode, $this->heloName) . '[ \t]*(;|$)/D', $records[0])) {
            return new CheckResult('mta_sts', CheckResult::WARN, "The MTA-STS id at $name does not match the current policy, so senders may keep an old copy.", $expected);
        }
        $host = 'mta-sts.' . $bounce;
        $type = str_contains($this->serverIp, ':') ? 'AAAA' : 'A';
        $a = $this->dns->query($host, $type);
        if (Resolver::failed($a['status'])) return $this->unknown('mta_sts', $host);
        if (!$this->hasIp($a['records'])) {
            return new CheckResult('mta_sts', CheckResult::WARN, "$host does not resolve to this server's address ({$this->serverIp}), so senders cannot fetch the policy.", "$host. $type {$this->serverIp}");
        }
        return new CheckResult('mta_sts', CheckResult::PASS, "The MTA-STS records for $bounce are in place.");
    }

    private function unknown(string $check, string $name, string $message = ''): CheckResult
    {
        return new CheckResult($check, CheckResult::UNKNOWN, $message !== '' ? $message : "Could not look up $name just now (timeout or resolver trouble). Try again shortly.");
    }

    /** @param list<string> $addresses */
    private function hasIp(array $addresses): bool
    {
        $want = @inet_pton($this->serverIp);
        foreach ($addresses as $a) if (@inet_pton($a) === $want) return true;
        return false;
    }

    /** @param list<string> $txts @return list<string> */
    private static function spfRecords(array $txts): array
    {
        return array_values(array_filter($txts, fn($t) => (bool) preg_match('/^\s*v=spf1(\s|$)/i', $t)));
    }

    private static function lastToken(string $mx): string
    {
        $parts = preg_split('/\s+/', trim($mx));
        return (string) end($parts);
    }

    /** @return array{0: string, 1: ?int} host and optional prefix length of an a/mx argument */
    private static function hostAndCidr(string $arg, string $default, bool $ipv6 = false): array
    {
        // Dual form "host/v4len//v6len": the server's address family picks which length applies.
        $cidr = null;
        if (preg_match('~^(.*?)(?:/(\d{1,3}))?(?://(\d{1,3}))?$~', $arg, $m) && (($m[2] ?? '') !== '' || ($m[3] ?? '') !== '')) {
            $arg = $m[1];
            $pick = $ipv6 ? ($m[3] ?? '') : ($m[2] ?? '');
            $cidr = $pick === '' ? null : (int) $pick;
        }
        $host = str_starts_with($arg, ':') ? strtolower(substr($arg, 1)) : $default;
        return [$host, $cidr];
    }

    /** True when $ip is inside $net ("addr" or "addr/prefix"). */
    public static function ipInNet(string $ip, string $net): bool
    {
        [$addr, $prefix] = array_pad(explode('/', $net, 2), 2, null);
        if ($prefix !== null && !ctype_digit($prefix)) return false; // a garbled prefix must not read as /0
        $a = @inet_pton($ip);
        $b = @inet_pton((string) $addr);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
        $bits = $prefix === null ? strlen($a) * 8 : max(0, min((int) $prefix, strlen($a) * 8));
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
        $rest = $bits % 8;
        if ($rest === 0) return true;
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}
