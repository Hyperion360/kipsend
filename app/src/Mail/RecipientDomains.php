<?php // app/src/Mail/RecipientDomains.php
namespace App\Mail;
use Kip\Database;

/**
 * Checks that a recipient's domain can receive mail at all: an MX record, or
 * failing that an A or AAAA record (RFC 5321 implicit MX). A single MX of "."
 * is a null MX (RFC 7505): the domain says it accepts no mail.
 *
 * Only a definite answer blocks a send. A timeout or SERVFAIL is 'unknown' and
 * the send goes ahead, because a flaky resolver must not stop real mail.
 * Verdicts are cached: an hour when valid, ten minutes when not, so a domain
 * that was just fixed is retried soon. One request looks up at most ten uncached
 * domains; the rest come back unknown, so a key cannot make the server wait on 50 lookups.
 */
final class RecipientDomains
{
    public const VALID = 'valid';
    public const INVALID = 'invalid';
    public const UNKNOWN = 'unknown';

    private const TTL_VALID = 3600;
    private const TTL_INVALID = 600;
    private const EFFORT_SECONDS = 3;
    /** Uncached domains looked up in one request; a send holds at most 50 recipients. */
    private const MAX_LOOKUPS = 10;

    /** @var \Closure(string, string): (list<string>|null) */
    private \Closure $resolver;
    private bool $skip;

    /**
     * The resolver takes a domain and a record type ('MX', 'A' or 'AAAA') and
     * returns the targets (MX hosts or IP addresses). An empty list means the
     * name definitely has no such record; null means the lookup failed or
     * timed out and nothing can be said.
     */
    public function __construct(private Database $db, ?callable $resolver = null, ?bool $skip = null)
    {
        // DEV ONLY: with KIPSEND_SKIP_RECIPIENT_DNS on, every recipient domain counts as valid, so a machine with
        // no DNS can run the quick start. On a server it would let mail to dead domains through. deploy/install.sh refuses it.
        $this->skip = $skip ?? in_array(strtolower(trim((string) getenv('KIPSEND_SKIP_RECIPIENT_DNS'))), ['1', 'true', 'yes', 'on'], true);
        $this->resolver = $resolver !== null ? \Closure::fromCallable($resolver) : self::systemResolver();
    }

    /** @param list<string> $domains lowercase domain names
     *  @return array<string, string> domain => VALID|INVALID|UNKNOWN */
    public function check(array $domains): array
    {
        $out = [];
        $lookups = 0;
        foreach (array_unique($domains) as $domain) {
            if ($this->skip) { $out[$domain] = self::VALID; continue; }
            $out[$domain] = $this->cached($domain) ?? (
                // Past the cap a name is left unchecked rather than slowing the request down: only a definite answer blocks.
                $lookups++ < self::MAX_LOOKUPS ? $this->lookupAndCache($domain) : self::UNKNOWN
            );
        }
        return $out;
    }

    private function cached(string $domain): ?string
    {
        $cached = $this->db->one('SELECT result, checked_at FROM dns_cache WHERE name = ?', [$domain]);
        if ($cached !== null) {
            $ttl = $cached['result'] === self::VALID ? self::TTL_VALID : self::TTL_INVALID;
            if (strtotime($cached['checked_at'] . ' UTC') + $ttl > time()) return $cached['result'];
        }
        return null;
    }

    private function lookupAndCache(string $domain): string
    {
        $verdict = $this->lookup($domain);
        if ($verdict !== self::UNKNOWN) {
            $this->db->query(
                'INSERT INTO dns_cache (name, result, checked_at) VALUES (?,?,?)
                 ON CONFLICT(name) DO UPDATE SET result = excluded.result, checked_at = excluded.checked_at',
                [$domain, $verdict, gmdate('Y-m-d H:i:s')]
            );
        }
        return $verdict;
    }

    private function lookup(string $domain): string
    {
        $mx = ($this->resolver)($domain, 'MX');
        if ($mx !== null && $mx !== []) {
            $hosts = array_map(fn($h) => rtrim(strtolower($h), '.'), $mx);
            // Null MX: one record whose target is the root.
            return count($hosts) === 1 && $hosts[0] === '' ? self::INVALID : self::VALID;
        }
        $definite = $mx === [];
        foreach (['A', 'AAAA'] as $type) {
            $addr = ($this->resolver)($domain, $type);
            if ($addr === null) { $definite = false; continue; }
            if ($addr !== []) return self::VALID;
        }
        return $definite ? self::INVALID : self::UNKNOWN;
    }

    /**
     * The default resolver, on dns_get_record. It returns false for NXDOMAIN
     * and for a broken resolver alike, so a false is only believed (as "no
     * records") when it came back quickly and a lookup of a name that always
     * exists still works. A slow false is a timeout: 'unknown'.
     */
    private static function systemResolver(): \Closure
    {
        return static function (string $domain, string $type): ?array {
            $kinds = ['MX' => DNS_MX, 'A' => DNS_A, 'AAAA' => DNS_AAAA];
            $began = microtime(true);
            $rows = @dns_get_record($domain . '.', $kinds[$type]);
            if ($rows === false) {
                if (microtime(true) - $began >= self::EFFORT_SECONDS) return null;
                return @dns_get_record('a.root-servers.net.', DNS_A) ? [] : null;
            }
            return array_map(fn($r) => $type === 'MX' ? (string) ($r['target'] ?? '') : (string) ($r['ip'] ?? $r['ipv6'] ?? ''), $rows);
        };
    }
}
