<?php // app/src/Mail/Reconciler.php
namespace App\Mail;
use Kip\Database;

/**
 * A message is saved as queued before it is handed to Postfix. If the process dies in
 * between, nothing will ever report on it. Postfix gives up after 12 hours, so a row
 * still queued 14 hours on with no delivery event was never handed off: mark it failed
 * so it stops counting as in flight and the sender can see what happened.
 */
final class Reconciler
{
    public const GRACE_SECONDS = 14 * 3600;

    /** updated_at too: a manual retry requeues an old row and must get a fresh grace period. */
    public const SQL = "UPDATE messages SET status = 'failed', detail = 'never_handed_off', updated_at = ?
              WHERE status = 'queued' AND created_at < ? AND updated_at < ?
                AND NOT EXISTS (SELECT 1 FROM message_events e WHERE e.message_id = messages.id AND e.kind != 'queued')";

    public function __construct(private Database $db, private \Closure $clock) {}

    /** @return int rows marked failed */
    public function run(): int
    {
        $at = ($this->clock)();
        $cutoff = gmdate('Y-m-d H:i:s', $at - self::GRACE_SECONDS);
        return $this->db->query(self::SQL, [gmdate('Y-m-d H:i:s', $at), $cutoff, $cutoff])->rowCount();
    }
}
