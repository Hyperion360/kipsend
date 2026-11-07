<?php // app/src/Dashboard/KeyList.php
namespace App\Dashboard;
use Kip\Database;

/** The API keys screen: every key with today's usage, plus the domains a new key can be scoped to. One query. */
final class KeyList
{
    public function __construct(private Database $db) {}

    /** @return array{keys: list<array<string,mixed>>, domains: list<array{id:int,name:string}>} */
    public function load(?int $now = null): array
    {
        $rows = $this->db->all(
            "SELECT 'k' AS k, a.id AS id, a.name AS n, a.key_prefix AS prefix, d.name AS domain, a.daily_limit AS lim,
                    (SELECT COUNT(*) FROM messages m WHERE m.api_key_id = a.id AND m.created_at >= ?
                        AND m.status != 'suppressed' AND COALESCE(m.detail, '') != 'recipient_domain_invalid') AS used,
                    a.last_used_at AS last_used_at, a.revoked_at AS revoked_at, a.created_at AS created_at, a.spam_policy AS spam_policy, a.spam_min_score AS spam_min
               FROM api_keys a LEFT JOIN domains d ON d.id = a.domain_id
             UNION ALL
             SELECT 'd', id, name, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL FROM domains",
            [gmdate('Y-m-d', $now ?? time()) . ' 00:00:00']
        );
        $keys = [];
        $domains = [];
        foreach ($rows as $r) {
            if ($r['k'] === 'd') $domains[] = ['id' => (int) $r['id'], 'name' => (string) $r['n']]; else $keys[] = $r;
        }
        // Live keys first, then newest first.
        usort($keys, fn ($x, $y) => [$x['revoked_at'] !== null, $y['id']] <=> [$y['revoked_at'] !== null, $x['id']]);
        usort($domains, fn ($x, $y) => $x['name'] <=> $y['name']);
        return ['keys' => $keys, 'domains' => $domains];
    }
}
