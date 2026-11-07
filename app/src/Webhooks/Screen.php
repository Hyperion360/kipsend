<?php // app/src/Webhooks/Screen.php
namespace App\Webhooks;
use Kip\Database;

/** Reads for the webhooks screens. Each page is exactly one query. */
final class Screen
{
    public const RECENT = 50;

    public function __construct(private Database $db) {}

    /**
     * Every webhook with the outcome of its latest finished attempt, plus the
     * domains the create form can pick from (folded in with UNION ALL).
     *
     * @return array{hooks: list<array<string,mixed>>, domains: list<array{id:int,name:string}>}
     */
    public function index(): array
    {
        $rows = $this->db->all(
            "SELECT 'w' AS k, w.id AS id, w.url AS a, w.events AS b, d.name AS c, w.active AS active, w.created_at AS created_at,
                    l.state AS last_state, l.status_code AS last_code, l.attempted_at AS last_at
               FROM webhooks w
               LEFT JOIN domains d ON d.id = w.domain_id
               LEFT JOIN webhook_deliveries l ON l.id = (SELECT MAX(x.id) FROM webhook_deliveries x WHERE x.webhook_id = w.id AND x.state NOT IN ('pending', 'cancelled'))
             UNION ALL
             SELECT 'd', id, name, NULL, NULL, NULL, NULL, NULL, NULL, NULL FROM domains"
        );
        $hooks = [];
        $domains = [];
        foreach ($rows as $r) {
            if ($r['k'] === 'd') { $domains[] = ['id' => (int) $r['id'], 'name' => (string) $r['a']]; continue; }
            $hooks[] = ['id' => (int) $r['id'], 'url' => $r['a'], 'events' => explode(',', (string) $r['b']), 'domain' => $r['c'],
                'active' => (bool) $r['active'], 'created_at' => $r['created_at'],
                'last_state' => $r['last_state'], 'last_code' => $r['last_code'], 'last_at' => $r['last_at']];
        }
        usort($hooks, fn ($x, $y) => $y['id'] <=> $x['id']);
        usort($domains, fn ($x, $y) => $x['name'] <=> $y['name']);
        return ['hooks' => $hooks, 'domains' => $domains];
    }

    /**
     * One webhook and its newest deliveries, or null when it does not exist.
     *
     * @return array{hook: array<string,mixed>, deliveries: list<array<string,mixed>>}|null
     */
    public function show(int $id): ?array
    {
        $rows = $this->db->all(
            "SELECT w.id AS w_id, w.url AS w_url, w.events AS w_events, w.active AS w_active, w.created_at AS w_created, dm.name AS w_domain,
                    d.id AS d_id, d.attempt, d.status_code, d.response_excerpt, d.error, d.duration_ms, d.state, d.attempted_at, d.next_attempt_at,
                    e.event AS d_event, e.public_id AS d_event_id, e.message_public_id AS d_message
               FROM webhooks w
               LEFT JOIN domains dm ON dm.id = w.domain_id
               LEFT JOIN (SELECT * FROM webhook_deliveries WHERE webhook_id = ? ORDER BY id DESC LIMIT " . self::RECENT . ") d ON 1 = 1
               LEFT JOIN webhook_events e ON e.id = d.event_id
              WHERE w.id = ?
              ORDER BY d.id DESC",
            [$id, $id]
        );
        if ($rows === []) return null;
        $f = $rows[0];
        $hook = ['id' => (int) $f['w_id'], 'url' => $f['w_url'], 'events' => explode(',', (string) $f['w_events']),
            'active' => (bool) $f['w_active'], 'created_at' => $f['w_created'], 'domain' => $f['w_domain']];
        $deliveries = array_values(array_filter($rows, fn ($r) => $r['d_id'] !== null));
        return ['hook' => $hook, 'deliveries' => $deliveries];
    }
}
