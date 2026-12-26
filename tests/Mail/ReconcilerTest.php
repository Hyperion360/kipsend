<?php // tests/Mail/ReconcilerTest.php
namespace App\Tests\Mail;
use App\Mail\Reconciler;
use App\Tests\Ops\OpsTestCase;

final class ReconcilerTest extends OpsTestCase
{
    private function reconciler(): Reconciler { return new Reconciler($this->db, fn() => $this->now); }
    private function statusOf(int $id): string { return $this->db->one('SELECT status FROM messages WHERE id = ?', [$id])['status']; }

    private function addEvent(int $id, string $kind, string $queueId, int $offset): void
    {
        $this->db->query("INSERT INTO message_events (message_id, queue_id, recipient, kind, type, event_at, created_at) VALUES (?,?,?,?,?,?,?)",
            [$id, $queueId, 'a@dest.test', $kind, $kind === 'queued' ? 'none' : 'soft', $this->stamp($offset), $this->stamp($offset)]);
    }

    public function test_a_queued_row_older_than_14_hours_with_no_events_is_failed(): void
    {
        $id = $this->msg($this->stamp(-(14 * 3600) - 1), 'queued');
        $this->assertSame(1, $this->reconciler()->run());
        $this->assertSame('failed', $this->statusOf($id));
        $this->assertSame('never_handed_off', $this->db->one('SELECT detail FROM messages WHERE id = ?', [$id])['detail']);
        $this->assertSame($this->stamp(), $this->db->one('SELECT updated_at FROM messages WHERE id = ?', [$id])['updated_at']);
    }

    public function test_a_row_exactly_at_the_14_hour_edge_is_left_alone(): void
    {
        $id = $this->msg($this->stamp(-14 * 3600), 'queued');
        $this->assertSame(0, $this->reconciler()->run());
        $this->assertSame('queued', $this->statusOf($id));
    }

    public function test_a_queued_row_with_a_postfix_event_is_left_alone(): void
    {
        $id = $this->msg($this->stamp(-20 * 3600), 'queued');
        $this->addEvent($id, 'deferred', 'Q1', -19 * 3600);
        $this->assertSame(0, $this->reconciler()->run());
        $this->assertSame('queued', $this->statusOf($id));
    }

    public function test_the_placeholder_event_from_a_manual_retry_does_not_protect_a_stuck_row(): void
    {
        $id = $this->msg($this->stamp(-20 * 3600), 'queued');
        $this->addEvent($id, 'queued', 'retry-1-aa', -19 * 3600);
        $this->assertSame(1, $this->reconciler()->run());
    }

    public function test_a_just_retried_row_with_an_old_created_at_is_left_alone(): void
    {
        $id = $this->msg($this->stamp(-30 * 3600), 'queued');
        $this->db->query('UPDATE messages SET updated_at = ? WHERE id = ?', [$this->stamp(-3600), $id]);
        $this->addEvent($id, 'queued', 'retry-1-aa', -3600);
        $this->assertSame(0, $this->reconciler()->run());
        $this->assertSame('queued', $this->statusOf($id));
    }

    public function test_other_statuses_are_never_touched(): void
    {
        $ids = [];
        foreach (['delivered', 'deferred', 'bounced', 'failed', 'suppressed'] as $s) $ids[$s] = $this->msg($this->stamp(-30 * 3600), $s);
        $this->assertSame(0, $this->reconciler()->run());
        foreach ($ids as $s => $id) $this->assertSame($s, $this->statusOf($id));
    }

    public function test_running_twice_is_a_no_op_the_second_time(): void
    {
        $this->msg($this->stamp(-20 * 3600), 'queued');
        $this->assertSame(1, $this->reconciler()->run());
        $this->assertSame(0, $this->reconciler()->run());
    }

    public function test_the_update_is_answered_by_the_status_created_index(): void
    {
        $plan = implode("\n", array_column($this->db->all('EXPLAIN QUERY PLAN ' . Reconciler::SQL, [$this->stamp(), $this->stamp(-14 * 3600), $this->stamp(-14 * 3600)]), 'detail'));
        $this->assertStringContainsString('idx_messages_status_created', $plan);
    }

    public function test_silence_is_judged_only_up_to_where_the_log_reader_has_got(): void
    {
        // The reader last reached the end of the log 5 hours ago and has been down since.
        (new \App\Ops\Settings($this->db))->set(\App\Mail\Bounce\LogTailer::CAUGHT_UP_KEY, (string) ($this->now - 5 * 3600));
        $unread = $this->msg($this->stamp(-15 * 3600), 'queued');
        $old = $this->msg($this->stamp(-20 * 3600), 'queued');

        $this->assertSame(1, $this->reconciler()->run());
        $this->assertSame('queued', $this->statusOf($unread));
        $this->assertSame('failed', $this->statusOf($old));
    }
}
