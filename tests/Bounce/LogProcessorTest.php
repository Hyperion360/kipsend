<?php // tests/Bounce/LogProcessorTest.php
namespace App\Tests\Bounce;

final class LogProcessorTest extends BounceTestCase
{
    public function test_delivered_message_is_recorded_with_reply_and_counters(): void
    {
        $pid = $this->message(1, 'alice@gmail.com');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'alice@gmail.com', '2.0.0', 'sent', '250 2.0.0 OK')]);
        $this->assertSame('delivered', $this->statusOf($pid));
        $row = $this->db->one('SELECT * FROM message_events');
        $this->assertSame('sent', $row['kind']);
        $this->assertSame('2.0.0', $row['dsn']);
        $this->assertSame('mx.dest.test', $row['relay']);
        $this->assertSame('250 2.0.0 OK', $this->db->one('SELECT detail FROM messages')['detail']);
        $s = $this->db->one('SELECT * FROM daily_stats');
        $this->assertSame('2026-11-07', $s['day']);
        $this->assertSame([1, 1, 0, 0, 0], [(int) $s['sent'], (int) $s['delivered'], (int) $s['bounced'], (int) $s['deferred'], (int) $s['complaints']]);
    }

    public function test_hard_bounce_suppresses_on_first_occurrence_and_keeps_the_reply(): void
    {
        $pid = $this->message(1, 'Ghost@Gmail.com');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'ghost@gmail.com', '5.1.1', 'bounced', 'host x said: 550 5.1.1 does not exist')]);
        $this->assertSame('bounced', $this->statusOf($pid));
        $this->assertSame(['ghost@gmail.com' => 'hard_bounce'], $this->suppress->among(['ghost@gmail.com']));
        $sup = $this->db->one('SELECT * FROM suppressions');
        $this->assertNull($sup['expires_at']);
        $this->assertSame('5.1.1', $sup['dsn']);
    }

    public function test_mailbox_full_and_policy_block_fail_the_message_but_not_the_address(): void
    {
        $a = $this->message(1, 'full@outlook.com');
        $b = $this->message(2, 'blocked@yahoo.com');
        $this->feed([
            self::qmgr('Q00000001', $a), self::smtp('Q00000001', 'full@outlook.com', '5.2.2', 'bounced', '552 5.2.2 Mailbox full'),
            self::qmgr('Q00000002', $b), self::smtp('Q00000002', 'blocked@yahoo.com', '5.7.1', 'bounced', '550 5.7.1 blocked'),
        ]);
        $this->assertSame('bounced', $this->statusOf($a));
        $this->assertSame('bounced', $this->statusOf($b));
        $this->assertSame(0, $this->rows('suppressions'));
        $this->assertSame([0, 1], array_column($this->db->all('SELECT reputation FROM message_events ORDER BY id'), 'reputation'));
    }

    public function test_no_such_domain_is_suppressed(): void
    {
        $pid = $this->message(1, 'x@nodomain-xyz.test');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'x@nodomain-xyz.test', '5.4.4', 'bounced', 'Host or domain name not found. Name service error')]);
        $this->assertArrayHasKey('x@nodomain-xyz.test', $this->suppress->among(['x@nodomain-xyz.test']));
    }

    public function test_deferred_then_sent_ends_delivered_and_a_late_deferral_cannot_regress_it(): void
    {
        $pid = $this->message(1, 'a@dest.test');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'a@dest.test', '4.7.0', 'deferred', 'rate limited', 'Nov  7 09:00:01')]);
        $this->assertSame('deferred', $this->statusOf($pid));
        $this->feed([self::smtp('Q00000001', 'a@dest.test', '2.0.0', 'sent', 'ok', 'Nov  7 09:10:00'), self::smtp('Q00000001', 'a@dest.test', '4.7.0', 'deferred', 'rate limited', 'Nov  7 09:11:00')]);
        $this->assertSame('delivered', $this->statusOf($pid));
    }

    public function test_expired_marks_the_message_expired(): void
    {
        $pid = $this->message(1, 'a@dest.test');
        $this->feed([
            self::qmgr('Q00000001', $pid),
            'Nov  7 21:40:00 mail1 postfix/qmgr[1]: Q00000001: from=<bounce+' . $pid . '@bounces.example.com>, status=expired, returned to sender',
        ]);
        $this->assertSame('expired', $this->statusOf($pid));
        $this->assertSame('expired', $this->db->one("SELECT kind FROM message_events")['kind']);
    }

    public function test_link_survives_across_batches_and_via_the_message_id_fallback(): void
    {
        $a = $this->message(1, 'a@dest.test');
        $b = $this->message(2, 'b@dest.test');
        $this->feed(["Nov  7 09:00:00 mail1 postfix/cleanup[1]: Q00000001: message-id=<$a@example.com>"]);
        $this->feed([self::qmgr('Q00000002', $b)]);
        $this->feed([self::smtp('Q00000001', 'a@dest.test', '2.0.0', 'sent', 'ok'), self::smtp('Q00000002', 'b@dest.test', '2.0.0', 'sent', 'ok')]);
        $this->assertSame('delivered', $this->statusOf($a));
        $this->assertSame('delivered', $this->statusOf($b));
    }

    public function test_events_for_unknown_queue_ids_are_skipped(): void
    {
        $r = $this->feed([self::smtp('ZZZZZZZZZ', 'a@dest.test', '2.0.0', 'sent', 'ok')]);
        $this->assertSame(1, $r['unlinked']);
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_other_recipients_on_a_shared_queue_entry_do_not_touch_this_message(): void
    {
        $pid = $this->message(1, 'kim@gmail.com');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'lee@yahoo.com', '5.1.1', 'bounced', 'no such user')]);
        $this->assertSame('queued', $this->statusOf($pid));
        $this->assertSame(0, $this->rows('suppressions'));
    }

    public function test_reprocessing_the_same_lines_never_double_counts(): void
    {
        $pid = $this->message(1, 'ghost@gmail.com');
        $lines = [self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'ghost@gmail.com', '5.1.1', 'bounced', 'no such user')];
        $first = $this->feed($lines);
        $again = $this->feed($lines);
        $this->assertSame(1, $first['events']);
        $this->assertSame(0, $again['events']);
        $this->assertSame(1, $again['duplicates']);
        $this->assertSame(1, $this->rows('message_events'));
        $s = $this->db->one('SELECT * FROM daily_stats');
        $this->assertSame([1, 1], [(int) $s['sent'], (int) $s['bounced']]);
    }

    public function test_a_replayed_old_line_cannot_lift_a_status_or_suppression(): void
    {
        $pid = $this->message(1, 'ghost@gmail.com');
        $bounce = self::smtp('Q00000001', 'ghost@gmail.com', '5.1.1', 'bounced', 'no such user');
        $this->feed([self::qmgr('Q00000001', $pid), $bounce]);
        $this->feed([$bounce]);
        $this->assertSame('bounced', $this->statusOf($pid));
        $this->assertCount(1, $this->suppress->among(['ghost@gmail.com']));
    }

    public function test_a_batch_is_one_transaction_and_failure_rolls_it_all_back(): void
    {
        $pid = $this->message(1, 'a@dest.test');
        $events = $this->parser->parse(self::qmgr('Q00000001', $pid));
        array_push($events, ...$this->parser->parse(self::smtp('Q00000001', 'a@dest.test', '2.0.0', 'sent', 'ok')));
        $this->processor->process($events);
        $this->assertSame(0, $this->db->transactionDepth());
        $this->assertSame(1, $this->rows('message_events'));

        // Break the last step of the batch: everything written before it must roll back.
        $this->db->query('DROP TABLE daily_stats');
        $more = $this->parser->parse(self::smtp('Q00000001', 'a@dest.test', '4.4.1', 'deferred', 'timeout', 'Nov  7 09:30:00'));
        try { $this->processor->process($more); $this->fail('expected a database error'); } catch (\PDOException) {}
        $this->assertSame(1, $this->rows('message_events'));
        $this->assertSame(0, $this->db->transactionDepth());
    }

    public function test_offset_is_saved_with_the_batch(): void
    {
        $this->processor->process([], ['path' => '/var/log/mail.log', 'inode' => 77, 'offset' => 1234]);
        $this->processor->process([], ['path' => '/var/log/mail.log', 'inode' => 77, 'offset' => 2000]);
        $row = $this->db->one('SELECT * FROM log_offsets');
        $this->assertSame([77, 2000], [(int) $row['inode'], (int) $row['offset']]);
        $this->assertSame(1, $this->rows('log_offsets'));
    }

    public function test_the_whole_fixture_log_processes_end_to_end(): void
    {
        $pids = [];
        foreach ([1 => 'alice@gmail.com', 2 => 'ghost@gmail.com', 3 => 'bob@outlook.com', 4 => 'carol@hotmail.com', 5 => 'nobody@contoso-mail.test',
                  6 => 'dave@yahoo.com', 7 => 'erin@nodomain-xyz.test', 8 => 'frank@gmail.com', 9 => 'gina@gmail.com', 10 => 'hank@slow-mx.test',
                  11 => 'ivy+news@alias.example.org', 12 => 'lee@yahoo.com', 13 => 'old@gmail.com'] as $n => $to) {
            $pids[$n] = $this->message($n, $to);
        }
        $lines = file(__DIR__ . '/../fixtures/postfix-mail.log');
        $events = [];
        foreach ($lines as $l) array_push($events, ...$this->parser->parse($l));
        $this->processor->process($events);
        $expect = [1 => 'delivered', 2 => 'bounced', 3 => 'bounced', 4 => 'bounced', 5 => 'bounced', 6 => 'bounced', 7 => 'bounced',
                   8 => 'deferred', 9 => 'deferred', 10 => 'expired', 11 => 'delivered', 12 => 'bounced', 13 => 'bounced'];
        foreach ($expect as $n => $st) $this->assertSame($st, $this->statusOf($pids[$n]), "message $n");
        $sup = $this->suppress->among(['ghost@gmail.com', 'bob@outlook.com', 'carol@hotmail.com', 'nobody@contoso-mail.test', 'dave@yahoo.com', 'erin@nodomain-xyz.test', 'lee@yahoo.com', 'old@gmail.com']);
        $keys = array_keys($sup);
        sort($keys);
        $this->assertSame(['erin@nodomain-xyz.test', 'ghost@gmail.com', 'lee@yahoo.com', 'nobody@contoso-mail.test', 'old@gmail.com'], $keys);
    }
}
