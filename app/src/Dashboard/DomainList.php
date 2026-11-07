<?php // app/src/Dashboard/DomainList.php
namespace App\Dashboard;
use Kip\Database;

/** The domains screen: every sending domain with its 30-day volume. One query. */
final class DomainList
{
    public function __construct(private Database $db) {}

    private const NAME = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/';

    /** @return list<array<string,mixed>> */
    public function load(?int $now = null): array
    {
        $now ??= time();
        $rows = $this->db->all(
            'SELECT d.id, d.name, d.bounce_domain, d.status, d.created_at,
                    (SELECT COALESCE(SUM(s.sent), 0) FROM daily_stats s WHERE s.domain_id = d.id AND s.day >= ?) AS sent30,
                    (SELECT MAX(CASE c.status WHEN \'fail\' THEN 3 WHEN \'warn\' THEN 2 WHEN \'unknown\' THEN 1 ELSE 0 END)
                       FROM dns_checks c WHERE COALESCE(c.domain_id, 0) = d.id) AS dns_rank,
                    (SELECT MAX(c.checked_at) FROM dns_checks c WHERE COALESCE(c.domain_id, 0) = d.id) AS dns_checked
               FROM domains d',
            [gmdate('Y-m-d', $now - (Overview::DAYS - 1) * 86400)]
        );
        usort($rows, fn ($x, $y) => $x['name'] <=> $y['name']);
        foreach ($rows as &$r) $r['dns_status'] = $r['dns_rank'] === null ? null : ['pass', 'unknown', 'warn', 'fail'][(int) $r['dns_rank']];
        return $rows;
    }

    public function nameOf(int $id): ?string
    {
        return $this->db->one('SELECT name FROM domains WHERE id = ?', [$id])['name'] ?? null;
    }

    public static function validName(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1;
    }

    /** Adds a pending domain. False when it already exists. */
    public function add(string $name, string $bounceDomain): bool
    {
        return $this->db->query(
            "INSERT INTO domains (name, bounce_domain, status, created_at) VALUES (?, ?, 'pending', ?) ON CONFLICT(name) DO NOTHING",
            [$name, $bounceDomain, gmdate('Y-m-d H:i:s')]
        )->rowCount() === 1;
    }

    public function setStatus(int $id, string $status): bool
    {
        return $this->db->query('UPDATE domains SET status = ? WHERE id = ?', [$status, $id])->rowCount() === 1;
    }
}
