<?php // app/src/Webhooks/Dispatcher.php
namespace App\Webhooks;
use Kip\Database;

/**
 * Turns outbox events into HTTP calls. Three steps, none of which holds a
 * transaction while talking to the network:
 *  1. fanOut: for each new event, queue one delivery per matching active webhook;
 *  2. deliverDue: send the deliveries that are due, then record each result;
 *  3. a failed attempt queues the next one on a fixed schedule, and the sixth failure is final.
 * Delivery is at least once. A receiver that needs exactly once should
 * de-duplicate on the event id inside the body.
 */
final class Dispatcher
{
    /** Seconds to wait after attempt 1, 2, 3, 4 and 5 fail: 1m, 5m, 30m, 2h, 6h. */
    public const BACKOFF = [60, 300, 1800, 7200, 21600];
    public const MAX_ATTEMPTS = 6;
    public const TIMEOUT = 10;
    private const BATCH = 20;

    /** @var callable(string,list<string>,string,?string,int):array{status:int,body:string,error:?string} */
    private $client;

    /** @param (callable(string,list<string>,string,?string,int):array{status:int,body:string,error:?string})|null $client */
    public function __construct(private Database $db, private UrlGuard $guard, $client = null)
    {
        $this->client = $client ?? new HttpClient();
    }

    /** One pass of work. Returns how many things it did, 0 when idle. */
    public function tick(?int $now = null): int
    {
        return $this->fanOut($now) + $this->deliverDue(self::BATCH, $now);
    }

    /**
     * Queues deliveries for events nobody has looked at yet. A webhook only
     * receives events newer than itself (since_event_id) and only while active.
     */
    public function fanOut(?int $now = null): int
    {
        $stamp = gmdate('Y-m-d H:i:s', $now ?? time());
        // The idle daemon asks once a second, so this look takes no lock.
        if ($this->db->one('SELECT 1 FROM webhook_events WHERE fanned_out_at IS NULL LIMIT 1') === null) return 0;
        return \App\Support\Tx::run($this->db, function () use ($stamp) {
            // Read under the write lock: an endpoint switched off or deleted a moment ago gets nothing.
            $events = $this->db->all('SELECT id, event, domain_id FROM webhook_events WHERE fanned_out_at IS NULL ORDER BY id LIMIT 200');
            if ($events === []) return 0;
            $hooks = $this->db->all('SELECT id, events, domain_id, since_event_id FROM webhooks WHERE active = 1');
            foreach ($events as $e) {
                foreach ($hooks as $h) {
                    if ((int) $e['id'] <= (int) $h['since_event_id']) continue;
                    if (!in_array($e['event'], explode(',', $h['events']), true)) continue;
                    if ($h['domain_id'] !== null && (int) $h['domain_id'] !== (int) $e['domain_id']) continue;
                    $this->queue((int) $h['id'], (int) $e['id'], 1, $stamp);
                }
            }
            $ids = array_column($events, 'id');
            $in = implode(',', array_fill(0, count($ids), '?'));
            $this->db->query("UPDATE webhook_events SET fanned_out_at = ? WHERE id IN ($in)", [$stamp, ...$ids]);
            return count($events);
        });
    }

    /** Queues a fresh first attempt of one event for one webhook (the test button and Redeliver). */
    public function queue(int $webhookId, int $eventId, int $attempt, string $when): int
    {
        $this->db->query(
            "INSERT INTO webhook_deliveries (webhook_id, event_id, attempt, next_attempt_at, state, created_at) VALUES (?,?,?,?,'pending',?)",
            [$webhookId, $eventId, $attempt, $when, gmdate('Y-m-d H:i:s')]
        );
        return (int) $this->db->lastInsertId();
    }

    public function deliverDue(int $limit = self::BATCH, ?int $now = null): int
    {
        $now ??= time();
        // Read everything needed first, then send with no transaction open.
        $due = $this->db->all(
            "SELECT d.id, d.attempt, d.webhook_id, d.event_id, w.url, w.secret, e.event, e.payload
               FROM webhook_deliveries d
               JOIN webhooks w ON w.id = d.webhook_id AND w.active = 1
               JOIN webhook_events e ON e.id = d.event_id
              WHERE d.state = 'pending' AND d.next_attempt_at <= ?
              ORDER BY d.next_attempt_at, d.id LIMIT $limit",
            [gmdate('Y-m-d H:i:s', $now)]
        );
        foreach ($due as $d) {
            // Each send can take seconds, and the webhook may be switched off or deleted meanwhile.
            $live = $this->db->one(
                "SELECT w.url, w.secret FROM webhook_deliveries d
                   JOIN webhooks w ON w.id = d.webhook_id AND w.active = 1
                  WHERE d.id = ? AND d.state = 'pending'",
                [$d['id']]
            );
            if ($live === null) continue;
            $d = array_merge($d, $live);
            $r = $this->send($d, $now);
            $this->record($d, $r, $now);
        }
        return count($due);
    }

    /**
     * Headers carry what a receiver needs to trust the call: the signature is
     * HMAC-SHA256 over "<timestamp>.<body>" so a captured request cannot be
     * replayed later with a fresh timestamp.
     *
     * @param array<string,mixed> $d
     * @return array{status:?int,excerpt:?string,error:?string,ms:int,ok:bool}
     */
    private function send(array $d, int $now): array
    {
        $started = microtime(true);
        $check = $this->guard->check($d['url']);
        if ($check['error'] !== null) {
            return ['status' => null, 'excerpt' => null, 'error' => 'Blocked: ' . $check['error'], 'ms' => 0, 'ok' => false];
        }
        $body = (string) $d['payload'];
        $ts = (string) $now;
        $headers = [
            'Content-Type: application/json',
            'User-Agent: Kipsend-Webhooks/1',
            'X-Kipsend-Event: ' . $d['event'],
            'X-Kipsend-Delivery: ' . $d['id'],
            'X-Kipsend-Timestamp: ' . $ts,
            'X-Kipsend-Signature: sha256=' . self::sign($ts, $body, (string) $d['secret']),
        ];
        try {
            $res = ($this->client)($d['url'], $headers, $body, $check['ip'], self::TIMEOUT);
        } catch (\Throwable $t) {
            $res = ['status' => 0, 'body' => '', 'error' => 'The request failed: ' . $t->getMessage()];
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        $status = (int) $res['status'];
        $ok = $res['error'] === null && $status >= 200 && $status < 300;
        $error = $res['error'] ?? ($ok ? null : "The endpoint answered HTTP $status.");
        $excerpt = $res['body'] === '' ? null : self::excerpt($res['body']);
        return ['status' => $status ?: null, 'excerpt' => $excerpt, 'error' => $error, 'ms' => $ms, 'ok' => $ok];
    }

    public static function sign(string $timestamp, string $body, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** First 500 characters of the reply, control characters flattened so it is safe to show. */
    private static function excerpt(string $body): string
    {
        $clean = preg_replace('/[\p{C}\s]+/u', ' ', mb_convert_encoding($body, 'UTF-8', 'UTF-8')) ?? '';
        return mb_substr(trim($clean), 0, 500);
    }

    /** @param array<string,mixed> $d @param array<string,mixed> $r */
    private function record(array $d, array $r, int $now): void
    {
        $attempt = (int) $d['attempt'];
        $state = $r['ok'] ? 'delivered' : ($attempt >= self::MAX_ATTEMPTS ? 'dead' : 'failed');
        \App\Support\Tx::run($this->db, function () use ($state, $d, $r, $now, $attempt) {
            // A failure never overwrites 'cancelled'. A delivery did happen, so it is recorded either way.
            $changed = $this->db->query(
                "UPDATE webhook_deliveries SET status_code = ?, response_excerpt = ?, error = ?, duration_ms = ?, state = ?, attempted_at = ?
                  WHERE id = ? AND (state = 'pending' OR ? = 'delivered')",
                [$r['status'], $r['excerpt'], $r['error'], $r['ms'], $state, gmdate('Y-m-d H:i:s', $now), $d['id'], $state]
            )->rowCount();
            if ($state === 'failed' && $changed === 1) {
                $this->queue((int) $d['webhook_id'], (int) $d['event_id'], $attempt + 1, gmdate('Y-m-d H:i:s', $now + self::BACKOFF[$attempt - 1]));
            }
        });
    }

    /**
     * Loop for bin/kipsend-webhooks. $once drains what is due now and returns.
     * Otherwise it sleeps one second whenever a pass found nothing to do.
     *
     * @param callable():bool $shouldStop checked between passes, so a pass is never cut in half
     * @param callable(int):void $sleep
     */
    public function run(bool $once, callable $shouldStop, callable $sleep): void
    {
        while (!$shouldStop()) {
            $n = $this->tick();
            if ($once) {
                if ($n === 0) return;
                continue;
            }
            if ($n === 0) $sleep(1);
        }
    }

    /** Drops old history so the tables stay small. Returns the rows removed. */
    public function purge(int $days): int
    {
        $cut = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $a = $this->db->query("DELETE FROM webhook_deliveries WHERE state != 'pending' AND created_at < ?", [$cut])->rowCount();
        $b = $this->db->query(
            'DELETE FROM webhook_events WHERE fanned_out_at IS NOT NULL AND created_at < ?
               AND NOT EXISTS (SELECT 1 FROM webhook_deliveries d WHERE d.event_id = webhook_events.id)',
            [$cut]
        )->rowCount();
        return $a + $b;
    }
}
