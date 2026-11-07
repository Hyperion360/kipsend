<?php // app/src/Ops/Retention.php
namespace App\Ops;
use Kip\Database;

/**
 * Deletes old messages and delivery events. Suppressions and daily_stats are
 * kept: they are small and they are the long-term memory. VACUUM is not run
 * here; it locks the database, so an operator picks the moment.
 */
final class Retention
{
    public function __construct(private Database $db) {}

    /** @return array{messages:int,events:int} rows deleted */
    public function run(int $days, int $now): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $this->db->begin();
        try {
            $events = $this->db->query('DELETE FROM message_events WHERE created_at < ? OR message_id IN (SELECT id FROM messages WHERE created_at < ?)', [$cutoff, $cutoff])->rowCount();
            // Queue links point at messages; remove those of the doomed rows first.
            $this->db->query('DELETE FROM queue_links WHERE message_id IN (SELECT id FROM messages WHERE created_at < ?)', [$cutoff]);
            $messages = $this->db->query('DELETE FROM messages WHERE created_at < ?', [$cutoff])->rowCount();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['messages' => $messages, 'events' => $events];
    }
}
