<?php // app/src/Dashboard/Overview.php
namespace App\Dashboard;
use Kip\Database;

/** Everything the overview page shows, fetched with one UNION ALL query. */
final class Overview
{
    public const DAYS = 30;
    /** A key at or past this share of its daily limit is listed under "needs attention". */
    public const NEAR_LIMIT = 0.8;

    public function __construct(private Database $db) {}

    /**
     * @return array{today: array<string,int>, month: array<string,int>, days: list<array<string,int|string>>,
     *               suppressions: int, queued: bool, pending: list<string>, disabled: list<string>, paused: list<string>,
     *               nearLimit: list<array{name:string,used:int,limit:int}>}
     */
    public function load(?int $now = null): array
    {
        $now ??= time();
        $today = gmdate('Y-m-d', $now);
        $since = gmdate('Y-m-d', $now - (self::DAYS - 1) * 86400);
        // One query: each branch fills the same seven columns, k says which kind of row it is.
        $rows = $this->db->all(
            "SELECT 'day' AS k, day AS a, SUM(sent) AS n1, SUM(delivered) AS n2, SUM(bounced) AS n3, SUM(deferred) AS n4, SUM(complaints) AS n5
               FROM daily_stats WHERE day >= ? GROUP BY day
             UNION ALL
             SELECT 'supp', NULL, COUNT(*), 0, 0, 0, 0 FROM suppressions WHERE expires_at IS NULL OR expires_at > ?
             UNION ALL
             SELECT 'queued', NULL, EXISTS (SELECT 1 FROM messages WHERE status = 'queued'), 0, 0, 0, 0
             UNION ALL
             SELECT 'pending', name, 0, 0, 0, 0, 0 FROM domains WHERE status = 'pending'
             UNION ALL
             SELECT 'disabled', name, 0, 0, 0, 0, 0 FROM domains WHERE status = 'disabled'
             UNION ALL
             SELECT 'paused', 'Domain ' || name, 0, 0, 0, 0, 0 FROM domains WHERE paused_at IS NOT NULL
             UNION ALL
             SELECT 'paused', 'API key ' || name || ' (' || key_prefix || ')', 0, 0, 0, 0, 0 FROM api_keys WHERE paused_at IS NOT NULL AND revoked_at IS NULL
             UNION ALL
             SELECT 'key', k.name || ' (' || k.key_prefix || ')', k.daily_limit,
                    (SELECT COUNT(*) FROM messages m WHERE m.api_key_id = k.id AND m.created_at >= ?
                        AND m.status != 'suppressed' AND COALESCE(m.detail, '') != 'recipient_domain_invalid'), 0, 0, 0
               FROM api_keys k WHERE k.revoked_at IS NULL AND k.daily_limit > 0",
            [$since, gmdate('Y-m-d H:i:s', $now), $today . ' 00:00:00']
        );

        $byDay = [];
        $out = ['suppressions' => 0, 'queued' => false, 'pending' => [], 'disabled' => [], 'paused' => [], 'nearLimit' => []];
        foreach ($rows as $r) {
            switch ($r['k']) {
                case 'day': $byDay[$r['a']] = $r; break;
                case 'supp': $out['suppressions'] = (int) $r['n1']; break;
                case 'queued': $out['queued'] = (bool) $r['n1']; break;
                case 'pending': case 'disabled': case 'paused': $out[$r['k']][] = (string) $r['a']; break;
                case 'key':
                    if ((int) $r['n2'] >= (int) $r['n1'] * self::NEAR_LIMIT) {
                        $out['nearLimit'][] = ['name' => (string) $r['a'], 'used' => (int) $r['n2'], 'limit' => (int) $r['n1']];
                    }
            }
        }
        $month = ['sent' => 0, 'delivered' => 0, 'bounced' => 0, 'deferred' => 0, 'complaints' => 0];
        $days = [];
        // Every day of the window gets a bar, including days with no mail.
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', $now - $i * 86400);
            $r = $byDay[$d] ?? null;
            $row = ['day' => $d, 'sent' => (int) ($r['n1'] ?? 0), 'delivered' => (int) ($r['n2'] ?? 0),
                    'bounced' => (int) ($r['n3'] ?? 0), 'deferred' => (int) ($r['n4'] ?? 0), 'complaints' => (int) ($r['n5'] ?? 0)];
            foreach ($month as $name => $_) $month[$name] += $row[$name];
            $days[] = $row;
        }
        $last = $days[self::DAYS - 1];
        $out['today'] = array_diff_key($last, ['day' => 1]);
        $out['month'] = $month;
        $out['days'] = $days;
        return $out;
    }
}
