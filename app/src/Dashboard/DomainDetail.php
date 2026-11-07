<?php // app/src/Dashboard/DomainDetail.php
namespace App\Dashboard;
use Kip\Database;

/**
 * One domain for its detail screen: the row, its DKIM keys, and the latest
 * result of each DNS check (its own, plus the server-wide ones that apply to
 * every domain). Three kinds of row are folded into one query.
 */
final class DomainDetail
{
    public function __construct(private Database $db) {}

    /** @return array{domain:array<string,mixed>,keys:list<array<string,mixed>>,checks:array<string,array<string,mixed>>,server:array<string,array<string,mixed>>}|null */
    public function find(int $id): ?array
    {
        $rows = $this->db->all(
            "SELECT 'd' AS k, name AS a, bounce_domain AS b, status AS c, paused_at AS d, paused_reason AS e, created_at AS f, id AS n FROM domains WHERE id = ?
             UNION ALL
             SELECT 'k', selector, public_key, status, created_at, activated_at, NULL, id FROM dkim_keys WHERE domain_id = ?
             UNION ALL
             SELECT CASE WHEN domain_id IS NULL THEN 's' ELSE 'c' END, \"check\", status, message, expected, checked_at, NULL, id
               FROM dns_checks WHERE COALESCE(domain_id, 0) IN (CAST(? AS INTEGER), 0)",
            [$id, $id, $id]
        );
        $domain = null;
        $keys = [];
        $checks = [];
        $server = [];
        foreach ($rows as $r) {
            switch ($r['k']) {
                case 'd':
                    $domain = ['id' => (int) $r['n'], 'name' => $r['a'], 'bounce_domain' => $r['b'], 'status' => $r['c'], 'paused_at' => $r['d'], 'paused_reason' => $r['e'], 'created_at' => $r['f']];
                    break;
                case 'k':
                    $keys[] = ['id' => (int) $r['n'], 'selector' => $r['a'], 'public_key' => $r['b'], 'status' => $r['c'], 'created_at' => $r['d'], 'activated_at' => $r['e']];
                    break;
                default:
                    $c = ['status' => $r['b'], 'message' => $r['c'], 'expected' => $r['d'], 'checked_at' => $r['e']];
                    if ($r['k'] === 's') $server[$r['a']] = $c; else $checks[$r['a']] = $c;
            }
        }
        if ($domain === null) return null;
        usort($keys, fn ($x, $y) => $x['id'] <=> $y['id']);
        return ['domain' => $domain, 'keys' => $keys, 'checks' => $checks, 'server' => $server];
    }
}
