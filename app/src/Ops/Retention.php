<?php // app/src/Ops/Retention.php
namespace App\Ops;
use App\Mail\UnsubscribeLinks;
use App\Support\Tx;
use Kip\Database;

/**
 * Deletes old messages, delivery events, webhook outbox rows, DMARC reports and unsubscribe links. Suppressions and
 * daily_stats are kept: they are small and they are the long-term memory. VACUUM is not run
 * here; it locks the database, so an operator picks the moment. Work is done in chunks of
 * CHUNK rows per transaction so senders waiting for the write lock are never held up for seconds.
 */
final class Retention
{
    /** Stored raw copies (kept only so Retry works) are dropped after this many days, well before the rows themselves. */
    public const RAW_DAYS = 7;

    /** DMARC reports are kept this long, whatever the window for the rest. */
    public const DMARC_DAYS = 90;

    /** Rows removed per transaction. The write lock is held for one chunk at a time, never for the whole run. */
    public const CHUNK = 10000;

    public function __construct(private Database $db, private int $chunk = self::CHUNK) {}

    /** @return array{messages:int,events:int,webhook_deliveries:int,webhook_events:int} rows deleted */
    public function run(int $days, int $now, int $linkDays = UnsubscribeLinks::DAYS): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $events = 0;
        $messages = $this->deleteMessages($cutoff, $events);
        // Events that are old on their own, whatever their message.
        $events += $this->sweep('message_events', 'created_at < ?', [$cutoff]);
        // Raw bodies are the bulk of the table and only useful for a retry soon after a failure.
        $rawCutoff = gmdate('Y-m-d H:i:s', $now - min($days, self::RAW_DAYS) * 86400);
        $this->sweep('messages', 'raw_message IS NOT NULL AND created_at < ?', [$rawCutoff], 'UPDATE messages SET raw_message = NULL');
        // Deliveries first (events are referenced by them). Only finished attempts go: a pending one is still owed.
        $deliveries = $this->sweep('webhook_deliveries', "state IN ('delivered','failed','dead') AND created_at < ?", [$cutoff]);
        // An event goes once it was fanned out and no delivery row (including a recent redelivery) still points at it.
        $hooks = $this->sweep(
            'webhook_events',
            'created_at < ? AND fanned_out_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM webhook_deliveries d WHERE d.event_id = webhook_events.id)',
            [$cutoff]
        );
        // Rows first: they are found through their report.
        $dmarcCutoff = gmdate('Y-m-d H:i:s', $now - self::DMARC_DAYS * 86400);
        $this->sweep('dmarc_rows', 'report_pk IN (SELECT id FROM dmarc_reports WHERE received_at < ?)', [$dmarcCutoff]);
        $this->sweep('dmarc_reports', 'received_at < ?', [$dmarcCutoff]);
        $this->forgetUnsubscribeLinks(gmdate('Y-m-d H:i:s', $now - UnsubscribeLinks::days($linkDays, $days) * 86400));
        return ['messages' => $messages, 'events' => $events, 'webhook_deliveries' => $deliveries, 'webhook_events' => $hooks];
    }

    /**
     * Messages with their queue links and events, oldest first, one chunk per transaction. A message
     * and its children go together, so a reader never sees an event without its message. Rows are
     * taken in created_at order from the index and vanish as they are deleted, so every chunk starts
     * at the front of the index and reads only what it deletes.
     */
    private function deleteMessages(string $cutoff, int &$events): int
    {
        $doomed = 'SELECT id FROM messages WHERE created_at < ? ORDER BY created_at, id LIMIT ' . $this->chunk;
        $total = 0;
        do {
            $n = Tx::run($this->db, function () use ($cutoff, $doomed, &$events) {
                $events += $this->db->query("DELETE FROM message_events WHERE message_id IN ($doomed)", [$cutoff])->rowCount();
                $this->db->query("DELETE FROM queue_links WHERE message_id IN ($doomed)", [$cutoff]);
                return $this->db->query("DELETE FROM messages WHERE id IN ($doomed)", [$cutoff])->rowCount();
            });
            $total += $n;
        } while ($n === $this->chunk);
        return $total;
    }

    /** Unsubscribe links have their own lifetime; the same chunked walk down the created_at index. */
    private function forgetUnsubscribeLinks(string $cutoff): void
    {
        $doomed = 'SELECT rowid FROM unsubscribe_links WHERE created_at < ? ORDER BY created_at LIMIT ' . $this->chunk;
        do {
            $n = Tx::run($this->db, fn() => $this->db->query("DELETE FROM unsubscribe_links WHERE rowid IN ($doomed)", [$cutoff])->rowCount());
        } while ($n === $this->chunk);
    }

    /**
     * Applies a delete (or $statement, an UPDATE with no WHERE) to the rows matching $where, one
     * chunk per transaction, walking the primary key upward so no pass rereads rows it skipped.
     *
     * @param array<int,mixed> $params
     * @return int rows changed
     */
    private function sweep(string $table, string $where, array $params, string $statement = ''): int
    {
        $statement = $statement !== '' ? $statement : "DELETE FROM $table";
        $total = 0;
        $after = 0;
        do {
            Tx::run($this->db, function () use ($table, $where, $params, $statement, &$ids, &$after, &$total) {
                $ids = $this->db->query("SELECT id FROM $table WHERE id > ? AND ($where) ORDER BY id LIMIT " . $this->chunk, [$after, ...$params])->fetchAll(\PDO::FETCH_COLUMN);
                if ($ids !== []) {
                    $first = (int) $ids[0];
                    $after = (int) end($ids);
                    $total += $this->db->query("$statement WHERE id BETWEEN ? AND ? AND ($where)", [$first, $after, ...$params])->rowCount();
                }
            });
        } while (count($ids) === $this->chunk);
        return $total;
    }
}
