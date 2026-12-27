<?php // app/src/Dashboard/DomainList.php
namespace App\Dashboard;
use Kip\Database;

/** The domains screen: every sending domain with its 30-day volume. One query. */
final class DomainList
{
    public function __construct(private Database $db) {}

    /** @return ?array{id:int,name:string} the domain a form named by number, or null when it is gone */
    public function byId(int $id): ?array
    {
        return $this->db->one('SELECT id, name FROM domains WHERE id = ?', [$id]);
    }

    private const NAME = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D';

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

    /** A name as it is stored: lower case, without the dot DNS tools put on the end. */
    public static function normalize(string $name): string
    {
        $name = strtolower(trim($name));
        return str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    }

    /**
     * The one way to add a domain, for the web screen and the command line: normalizes the
     * names, checks them, and inserts a pending row. Returns an error message, or null on success.
     * A bounce domain receives mail for the whole name, so it must not equal or sit under any
     * existing sending domain or bounce domain, and must not be the new domain itself.
     */
    public function register(string $name, ?string $bounceInput): ?string
    {
        $name = self::normalize($name);
        $bounce = self::normalize((string) $bounceInput);
        if ($bounce === '') $bounce = "bounces.$name";
        if (!self::validName($name) || !self::validName($bounce)) {
            return 'Enter a domain name such as example.com. The bounce domain, if you set one, must be a domain name too.';
        }
        $taken = [];
        foreach ($this->db->all('SELECT name, bounce_domain FROM domains WHERE name != ?', [$name]) as $r) {
            $taken[] = $r['name'];
            $taken[] = $r['bounce_domain'];
        }
        // Under its own domain is the normal case (bounces.example.com); only equal is wrong.
        if ($bounce === $name) return "The bounce domain cannot be the sending domain itself. Use a name such as bounces.$name.";
        foreach ($taken as $other) {
            if ($bounce === $other || str_ends_with($bounce, '.' . $other)) {
                return "The bounce domain $bounce overlaps $other. Pick one that is not a sending domain or a bounce domain, or under one.";
            }
        }
        return $this->add($name, $bounce) ? null : "$name is already on the list.";
    }

    /** Adds a pending domain. False when it already exists. */
    private function add(string $name, string $bounceDomain): bool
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
