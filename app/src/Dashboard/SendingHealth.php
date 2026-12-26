<?php // app/src/Dashboard/SendingHealth.php
namespace App\Dashboard;
use App\Ops\{Throttle, WarmUp};
use Kip\Database;

/**
 * Everything the settings (sending health) screen reads from the database,
 * folded into one UNION ALL query: each branch fills the same seven columns and
 * k says what kind of row it is. The queue depth is not here; it comes from
 * the mail server, not the database.
 */
final class SendingHealth
{
    /** Days of Postmaster and SNDS signals shown. */
    public const SIGNAL_DAYS = 7;

    public function __construct(private Database $db) {}

    /** The name of a sender row, for the resume form. $table is one of two fixed names chosen by the caller. */
    public function nameOf(string $table, int $id): ?string
    {
        if (!in_array($table, ['domains', 'api_keys'], true)) return null;
        return $this->db->one("SELECT name FROM $table WHERE id = ?", [$id])['name'] ?? null;
    }

    /**
     * @return array{
     *   warmup:array{cap:?int,used:int}, throttle:array<string,array{level:int,clean:int}>, domains:list<array<string,mixed>>, keys:list<array<string,mixed>>,
     *   blocklists:list<array<string,mixed>>, signals:list<array<string,mixed>>, alerts:list<array<string,mixed>>, server:list<array<string,mixed>>,
     *   tailer:array{path:?string,ran_at:?string,last_event_at:?string,last_event_kind:?string,last_event_to:?string}, suppress_dirty:bool, queue_cache:?string
     * }
     */
    public function load(int $warmupStart, ?int $now = null): array
    {
        $now ??= time();
        $rows = $this->db->all(
            "SELECT 'set' AS k, \"key\" AS a, value AS b, updated_at AS c, NULL AS d, NULL AS e, NULL AS f, NULL AS g FROM settings
             UNION ALL
             SELECT 'alert', \"key\", state, since, detail, NULL, NULL, NULL FROM alerts WHERE state != 'ok'
             UNION ALL
             SELECT 'bl', zone, listed, return_code, reason, error, checked_at, first_seen_listed FROM blocklist_checks
             UNION ALL
             SELECT 'pm', source, domain, day, spam_rate, domain_reputation, ip_reputation, auth_dkim FROM postmaster_stats WHERE day >= ?
             UNION ALL
             SELECT 'srv', \"check\", status, message, expected, checked_at, NULL, NULL FROM dns_checks WHERE COALESCE(domain_id, 0) = 0
             UNION ALL
             SELECT 'dom', name, id, paused_at, paused_reason, status, NULL, NULL FROM domains
             UNION ALL
             SELECT 'key', k.name, k.id, k.paused_at, k.paused_reason, k.daily_limit, k.key_prefix, d.name
               FROM api_keys k LEFT JOIN domains d ON d.id = k.domain_id WHERE k.revoked_at IS NULL
             UNION ALL
             SELECT 'off', path, offset, updated_at, NULL, NULL, NULL, NULL FROM log_offsets
             UNION ALL
             SELECT 'ev', kind, recipient, event_at, NULL, NULL, NULL, NULL FROM message_events WHERE id = (SELECT MAX(id) FROM message_events)
             UNION ALL
             SELECT 'used', COUNT(*), NULL, NULL, NULL, NULL, NULL, NULL FROM messages WHERE created_at >= ? AND status NOT IN ('suppressed', 'failed')",
            [gmdate('Y-m-d', $now - (self::SIGNAL_DAYS - 1) * 86400), gmdate('Y-m-d 00:00:00', $now)]
        );

        $out = [
            'warmup' => ['cap' => $warmupStart, 'used' => 0], 'throttle' => [], 'domains' => [], 'keys' => [], 'blocklists' => [], 'signals' => [],
            'alerts' => [], 'server' => [],
            'tailer' => ['path' => null, 'ran_at' => null, 'last_event_at' => null, 'last_event_kind' => null, 'last_event_to' => null],
            'suppress_dirty' => false, 'queue_cache' => null,
        ];
        foreach (array_keys(Throttle::GROUPS) as $g) $out['throttle'][$g] = ['level' => 0, 'clean' => 0];
        $retries = 0;
        foreach ($rows as $r) {
            switch ($r['k']) {
                case 'set':
                    if ($r['a'] === 'warmup_cap') $out['warmup']['cap'] = $r['b'] === WarmUp::OFF ? null : max(1, (int) $r['b']);
                    elseif ($r['a'] === WarmUp::RETRIES) $retries = $r['c'] >= gmdate('Y-m-d 00:00:00', $now) ? (int) $r['b'] : 0;
                    elseif (str_starts_with($r['a'], 'throttle:') && isset($out['throttle'][substr($r['a'], 9)])) {
                        $s = json_decode($r['b'], true);
                        if (is_array($s)) $out['throttle'][substr($r['a'], 9)] = ['level' => (int) ($s['level'] ?? 0), 'clean' => (int) ($s['clean'] ?? 0)];
                    } elseif ($r['a'] === 'suppress_dirty') $out['suppress_dirty'] = true;
                    elseif ($r['a'] === \App\Ops\QueueSize::KEY) $out['queue_cache'] = $r['b'];
                    break;
                case 'alert':
                    $out['alerts'][] = ['key' => $r['a'], 'state' => $r['b'], 'since' => $r['c'], 'detail' => $r['d']];
                    break;
                case 'bl':
                    $out['blocklists'][] = ['zone' => $r['a'], 'listed' => (int) $r['b'] === 1, 'code' => $r['c'], 'reason' => $r['d'], 'error' => $r['e'], 'checked_at' => $r['f'], 'since' => $r['g']];
                    break;
                case 'pm':
                    $out['signals'][] = ['source' => $r['a'], 'domain' => $r['b'], 'day' => $r['c'], 'spam_rate' => $r['d'], 'domain_reputation' => $r['e'], 'ip_reputation' => $r['f'], 'auth_dkim' => $r['g']];
                    break;
                case 'srv':
                    $out['server'][] = ['check' => $r['a'], 'status' => $r['b'], 'message' => $r['c'], 'expected' => $r['d'], 'checked_at' => $r['e']];
                    break;
                case 'dom':
                    $out['domains'][] = ['id' => (int) $r['b'], 'name' => $r['a'], 'paused_at' => $r['c'], 'paused_reason' => $r['d'], 'status' => $r['e']];
                    break;
                case 'key':
                    $out['keys'][] = ['id' => (int) $r['b'], 'name' => $r['a'], 'paused_at' => $r['c'], 'paused_reason' => $r['d'], 'daily_limit' => (int) $r['e'], 'prefix' => $r['f'], 'domain' => $r['g']];
                    break;
                case 'off':
                    // Several log files are unusual; the most recently read one is the live one.
                    if ($out['tailer']['ran_at'] === null || $r['c'] > $out['tailer']['ran_at']) $out['tailer'] = ['path' => basename((string) $r['a']), 'ran_at' => $r['c']] + $out['tailer'];
                    break;
                case 'ev':
                    $out['tailer']['last_event_kind'] = $r['a'];
                    $out['tailer']['last_event_to'] = $r['b'];
                    $out['tailer']['last_event_at'] = $r['c'];
                    break;
                case 'used':
                    $out['warmup']['used'] = (int) $r['a'];
            }
        }
        $out['warmup']['used'] += $retries;
        usort($out['domains'], fn ($x, $y) => $x['name'] <=> $y['name']);
        usort($out['keys'], fn ($x, $y) => $x['id'] <=> $y['id']);
        usort($out['blocklists'], fn ($x, $y) => $x['zone'] <=> $y['zone']);
        usort($out['signals'], fn ($x, $y) => [$y['day'], $x['source'], $x['domain']] <=> [$x['day'], $y['source'], $y['domain']]);
        usort($out['server'], fn ($x, $y) => $x['check'] <=> $y['check']);
        return $out;
    }
}
