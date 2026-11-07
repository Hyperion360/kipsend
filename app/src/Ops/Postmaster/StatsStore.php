<?php // app/src/Ops/Postmaster/StatsStore.php
namespace App\Ops\Postmaster;
use Kip\Database;

/** Writes one postmaster_stats row per source, subject and day. A second pull of the same day replaces the first. */
final class StatsStore
{
    public function __construct(private Database $db, private \Closure $clock) {}

    /** @param array{spam_rate?:?float,domain_reputation?:?string,ip_reputation?:?string,auth_dkim?:?float,auth_spf?:?float,auth_dmarc?:?float} $v */
    public function save(string $source, string $subject, string $day, array $v, array $raw): void
    {
        $this->db->query(
            'INSERT INTO postmaster_stats (source, domain, day, spam_rate, domain_reputation, ip_reputation, auth_dkim, auth_spf, auth_dmarc, raw, fetched_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(source, domain, day) DO UPDATE SET spam_rate = excluded.spam_rate, domain_reputation = excluded.domain_reputation,
               ip_reputation = excluded.ip_reputation, auth_dkim = excluded.auth_dkim, auth_spf = excluded.auth_spf,
               auth_dmarc = excluded.auth_dmarc, raw = excluded.raw, fetched_at = excluded.fetched_at',
            [$source, $subject, $day, $v['spam_rate'] ?? null, $v['domain_reputation'] ?? null, $v['ip_reputation'] ?? null,
             $v['auth_dkim'] ?? null, $v['auth_spf'] ?? null, $v['auth_dmarc'] ?? null,
             json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), gmdate('Y-m-d H:i:s', ($this->clock)())]
        );
    }
}
