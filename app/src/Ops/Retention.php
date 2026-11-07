<?php // app/src/Ops/Retention.php
namespace App\Ops;
use Kip\Database;

/**
 * Deletes old messages, delivery events and webhook outbox rows. Suppressions and daily_stats are
 * kept: they are small and they are the long-term memory. VACUUM is not run
 * here; it locks the database, so an operator picks the moment.
 */
final class Retention
{
    public function __construct(private Database $db) {}

    /** @return array{messages:int,events:int,webhook_deliveries:int,webhook_events:int} rows deleted */
    public function run(int $days, int $now): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $this->db->begin();
        try {
            $events = $this->db->query('DELETE FROM message_events WHERE created_at < ? OR message_id IN (SELECT id FROM messages WHERE created_at < ?)', [$cutoff, $cutoff])->rowCount();
            // Queue links point at messages; remove those of the doomed rows first.
            $this->db->query('DELETE FROM queue_links WHERE message_id IN (SELECT id FROM messages WHERE created_at < ?)', [$cutoff]);
            $messages = $this->db->query('DELETE FROM messages WHERE created_at < ?', [$cutoff])->rowCount();
            // Deliveries first (events are referenced by them). Only finished attempts go: a pending one is still owed.
            $deliveries = $this->db->query("DELETE FROM webhook_deliveries WHERE state IN ('delivered','failed','dead') AND created_at < ?", [$cutoff])->rowCount();
            // An event goes once it was fanned out and no delivery row (including a recent redelivery) still points at it.
            $hooks = $this->db->query(
                'DELETE FROM webhook_events WHERE created_at < ? AND fanned_out_at IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM webhook_deliveries d WHERE d.event_id = webhook_events.id)',
                [$cutoff]
            )->rowCount();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['messages' => $messages, 'events' => $events, 'webhook_deliveries' => $deliveries, 'webhook_events' => $hooks];
    }
}
