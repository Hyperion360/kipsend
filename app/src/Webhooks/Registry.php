<?php // app/src/Webhooks/Registry.php
namespace App\Webhooks;
use Kip\Database;

/** Changes to webhooks from the screen: create, switch on or off, rotate the secret, delete, send a test, redeliver. */
final class Registry
{
    public function __construct(private Database $db, private Emitter $emitter, private Dispatcher $dispatcher) {}

    /** @param list<string> $events @return array{id:int,secret:string} the secret exists in the clear only in this return value and the row */
    public function create(string $url, array $events, ?int $domainId): array
    {
        $secret = self::newSecret();
        $this->db->query(
            'INSERT INTO webhooks (url, secret, events, domain_id, active, since_event_id, created_at)
             VALUES (?,?,?,?,1,(SELECT COALESCE(MAX(id), 0) FROM webhook_events),?)',
            [$url, $secret, implode(',', $events), $domainId, gmdate('Y-m-d H:i:s')]
        );
        return ['id' => (int) $this->db->lastInsertId(), 'secret' => $secret];
    }

    private static function newSecret(): string
    {
        return 'whsec_' . bin2hex(random_bytes(24));
    }

    /** The new secret, or null when there is no such webhook. Pending retries sign with it too. */
    public function rotate(int $id): ?string
    {
        $secret = self::newSecret();
        return $this->db->query('UPDATE webhooks SET secret = ? WHERE id = ?', [$secret, $id])->rowCount() > 0 ? $secret : null;
    }

    /** Switching off also cancels waiting deliveries, so a later switch-on does not replay stale retries. */
    public function setActive(int $id, bool $active): bool
    {
        return \App\Support\Tx::run($this->db, function () use ($active, $id) {
            $changed = $this->db->query('UPDATE webhooks SET active = ? WHERE id = ?', [$active ? 1 : 0, $id])->rowCount() > 0;
            if ($changed && !$active) {
                $this->db->query(
                    "UPDATE webhook_deliveries SET state = 'cancelled', error = 'Cancelled: the endpoint was switched off.', attempted_at = ? WHERE webhook_id = ? AND state = 'pending'",
                    [gmdate('Y-m-d H:i:s'), $id]
                );
            }
            return $changed;
        });
    }

    public function delete(int $id): void
    {
        \App\Support\Tx::run($this->db, function () use ($id) {
            $this->db->query('DELETE FROM webhook_deliveries WHERE webhook_id = ?', [$id]);
            $this->db->query('DELETE FROM webhooks WHERE id = ?', [$id]);
        });
    }

    /**
     * A webhook.test event for this one endpoint, whatever events it subscribed to.
     * It is marked as already fanned out so no other endpoint receives it.
     */
    public function sendTest(int $id): bool
    {
        if ($this->db->one('SELECT id FROM webhooks WHERE id = ?', [$id]) === null) return false;
        \App\Support\Tx::run($this->db, function () use ($id) {
            $e = $this->emitter->emit('webhook.test', null, null, ['message' => 'This is a test event from Kipsend.', 'webhook_id' => $id]);
            $now = gmdate('Y-m-d H:i:s');
            $this->db->query('UPDATE webhook_events SET fanned_out_at = ? WHERE id = ?', [$now, $e['id']]);
            $this->dispatcher->queue($id, $e['id'], 1, $now);
        });
        return true;
    }

    /** Sends the same event again to the same endpoint as a new first attempt. */
    public function redeliver(int $deliveryId): ?int
    {
        $d = $this->db->one('SELECT webhook_id, event_id FROM webhook_deliveries WHERE id = ?', [$deliveryId]);
        if ($d === null) return null;
        $this->dispatcher->queue((int) $d['webhook_id'], (int) $d['event_id'], 1, gmdate('Y-m-d H:i:s'));
        return (int) $d['webhook_id'];
    }
}
