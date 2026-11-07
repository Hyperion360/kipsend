<?php // tests/Ops/RetentionTest.php
namespace App\Tests\Ops;
use App\Ops\Retention;

final class RetentionTest extends OpsTestCase
{
    public function test_it_deletes_only_rows_older_than_the_window_and_keeps_suppressions_and_stats(): void
    {
        $old = $this->stamp(-31 * 86400);
        $new = $this->stamp(-29 * 86400);
        $oldId = $this->msg($old);
        $newId = $this->msg($new);
        $this->event($oldId, 'sent', '2.0.0', $old);
        $this->event($newId, 'sent', '2.0.0', $new);
        $this->db->query("INSERT INTO queue_links (queue_id, message_id, created_at) VALUES ('QOLD', ?, ?), ('QNEW', ?, ?)", [$oldId, $old, $newId, $new]);
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('gone@dest.test','hard_bounce','dsn',?)", [$old]);
        $this->db->query("INSERT INTO daily_stats (day, domain_id, sent) VALUES ('2026-09-01', 1, 9)");

        $r = (new Retention($this->db))->run(30, $this->now);

        $this->assertSame(['messages' => 1, 'events' => 1, 'webhook_deliveries' => 0, 'webhook_events' => 0], $r);
        $this->assertSame([$newId], array_map('intval', array_column($this->db->all('SELECT id FROM messages'), 'id')));
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM message_events')['n']);
        $this->assertSame('QNEW', $this->db->one('SELECT queue_id FROM queue_links')['queue_id']);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM suppressions')['n']);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM daily_stats')['n']);
    }

    public function test_a_late_event_on_an_old_message_goes_with_the_message(): void
    {
        $oldId = $this->msg($this->stamp(-40 * 86400));
        $this->event($oldId, 'bounced', '5.1.1', $this->stamp(-1 * 86400));
        $r = (new Retention($this->db))->run(30, $this->now);
        $this->assertSame(1, $r['events']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM messages')['n']);
    }

    public function test_nothing_old_means_nothing_deleted(): void
    {
        $this->msg($this->stamp(-86400));
        $this->assertSame(['messages' => 0, 'events' => 0, 'webhook_deliveries' => 0, 'webhook_events' => 0], (new Retention($this->db))->run(30, $this->now));
    }

    private function hookEvent(string $at, bool $fanned = true): int
    {
        static $n = 0;
        $n++;
        $this->db->query('INSERT INTO webhook_events (public_id, event, payload, fanned_out_at, created_at) VALUES (?,?,?,?,?)', ["evt_$n", 'message.delivered', '{}', $fanned ? $at : null, $at]);
        return (int) $this->db->lastInsertId();
    }

    private function hookDelivery(int $hook, int $event, string $state, string $at): void
    {
        $this->db->query('INSERT INTO webhook_deliveries (webhook_id, event_id, state, next_attempt_at, created_at) VALUES (?,?,?,?,?)', [$hook, $event, $state, $at, $at]);
    }

    public function test_old_finished_webhook_rows_go_deliveries_before_events(): void
    {
        $old = $this->stamp(-31 * 86400);
        $this->db->query("INSERT INTO webhooks (url, secret, events, created_at) VALUES ('https://h.example.org','s','[]',?)", [$old]);
        $hook = (int) $this->db->lastInsertId();
        $e = $this->hookEvent($old);
        $this->hookDelivery($hook, $e, 'failed', $old);
        $this->hookDelivery($hook, $e, 'delivered', $old);
        $r = (new Retention($this->db))->run(30, $this->now);
        $this->assertSame(2, $r['webhook_deliveries']);
        $this->assertSame(1, $r['webhook_events']);
    }

    public function test_pending_deliveries_unsent_and_recent_rows_are_kept(): void
    {
        $old = $this->stamp(-31 * 86400);
        $new = $this->stamp(-86400);
        $this->db->query("INSERT INTO webhooks (url, secret, events, created_at) VALUES ('https://h.example.org','s','[]',?)", [$old]);
        $hook = (int) $this->db->lastInsertId();
        $pending = $this->hookEvent($old);
        $this->hookDelivery($hook, $pending, 'pending', $old);
        $this->hookEvent($old, false);                       // not yet fanned out
        $recentRedelivery = $this->hookEvent($old);
        $this->hookDelivery($hook, $recentRedelivery, 'delivered', $new);
        $this->hookDelivery($hook, $recentRedelivery, 'dead', $old);
        $r = (new Retention($this->db))->run(30, $this->now);
        $this->assertSame(1, $r['webhook_deliveries']);   // only the old dead one
        $this->assertSame(0, $r['webhook_events']);
        $this->assertSame(3, (int) $this->db->one('SELECT COUNT(*) n FROM webhook_events')['n']);
    }
}
