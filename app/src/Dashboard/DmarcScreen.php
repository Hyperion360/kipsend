<?php // app/src/Dashboard/DmarcScreen.php
namespace App\Dashboard;
use App\Mail\Dmarc\DmarcIngest;
use Kip\Database;

/** Totals per sending address from the DMARC reports of one domain, one page at a time. */
final class DmarcScreen
{
    public const PER_PAGE = 200;

    public function __construct(private Database $db) {}

    /** @return array{domain:array{id:int,name:string,bounce_domain:string},sources:list<array<string,mixed>>,next:?string}|null */
    public function show(int $id, string $after = ''): ?array
    {
        // The domain row and its totals, folded into one query. Not a join: with statistics for a single
        // domain SQLite scans `domains` and then sorts the grouped rows in a temporary B-tree.
        // The inner LIMIT is PER_PAGE plus one, to see whether another page follows.
        $rows = $this->db->all(
            "SELECT name, bounce_domain, NULL AS source_ip, NULL AS total, NULL AS dkim_pass, NULL AS spf_pass
               FROM domains WHERE id = ?
             UNION ALL
             SELECT * FROM (
                 SELECT NULL, NULL, source_ip, SUM(count), SUM(CASE WHEN dkim = 'pass' THEN count ELSE 0 END),
                        SUM(CASE WHEN spf = 'pass' THEN count ELSE 0 END)
                   FROM dmarc_rows WHERE domain_id = ? AND (source_sort, source_ip) > (?, ?)
                  GROUP BY source_sort, source_ip ORDER BY source_sort, source_ip LIMIT " . (self::PER_PAGE + 1) . ")",
            [$id, $id, $after === '' ? '' : DmarcIngest::sortKey($after), $after]
        );
        $domain = null;
        $sources = [];
        foreach ($rows as $r) {
            if ($r['source_ip'] !== null) $sources[] = $r;
            else $domain = ['id' => $id, 'name' => $r['name'], 'bounce_domain' => $r['bounce_domain']];
        }
        if ($domain === null) return null;
        $next = null;
        if (count($sources) > self::PER_PAGE) {
            $sources = array_slice($sources, 0, self::PER_PAGE);
            $next = $sources[self::PER_PAGE - 1]['source_ip'];
        }
        return ['domain' => $domain, 'sources' => $sources, 'next' => $next];
    }
}
