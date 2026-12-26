<?php // tests/Bounce/DoubleReportTest.php
namespace App\Tests\Bounce;
use App\Mail\Bounce\DsnIngest;

/**
 * Postfix logs a failed delivery and also mails a notice about it, so the same
 * attempt reaches the processor twice with two different queue ids.
 */
final class DoubleReportTest extends BounceTestCase
{
    private const TO = 'ghost@dest.test';

    private function notice(string $pid): string
    {
        $raw = str_replace(['{{PID}}', '{{TO}}', '{{RCPT}}'], [$pid, self::TO, self::TO], file_get_contents(__DIR__ . '/../fixtures/dsn-user-unknown.eml'));
        return (new DsnIngest($this->db, $this->processor))->handle($raw, "bounce+$pid@bounces.example.com");
    }

    private function logBounce(string $pid, string $qid = '4Z1AAA', string $time = '11:59:58', string $status = 'bounced'): array
    {
        return $this->feed([
            self::qmgr($qid, $pid, "Nov  7 $time"),
            self::smtp($qid, self::TO, '5.1.1', $status, '550 5.1.1 user unknown', "Nov  7 $time"),
        ]);
    }

    /** The row Retry writes when it hands a failed message back to Postfix. */
    private function retried(string $pid, string $at): void
    {
        $id = (int) $this->db->one('SELECT id FROM messages WHERE public_id = ?', [$pid])['id'];
        $this->db->query("UPDATE messages SET status = 'queued' WHERE id = ?", [$id]);
        $this->db->query(
            "INSERT INTO message_events (message_id, queue_id, recipient, kind, type, event_at, created_at) VALUES (?,?,?,'queued','none',?,?)",
            [$id, 'retry-1', self::TO, $at, $at]
        );
    }

    private function assertCountedTimes(int $times): void
    {
        $this->assertSame($times, (int) $this->db->one("SELECT COUNT(*) AS n FROM message_events WHERE kind IN ('bounced','expired')")['n'], 'timeline rows');
        $this->assertSame($times, (int) $this->db->one('SELECT SUM(bounced) AS n FROM daily_stats')['n'], 'bounced counter');
        $this->assertSame($times, (int) $this->db->one("SELECT COUNT(*) AS n FROM webhook_events WHERE event IN ('message.bounced','message.expired')")['n'], 'webhook events');
    }

    public function test_the_notice_after_the_log_line_is_not_counted_again(): void
    {
        $pid = $this->message(1, self::TO);
        $this->logBounce($pid);
        $this->assertSame('recorded', $this->notice($pid));
        $this->assertCountedTimes(1);
        $this->assertSame(['ghost@dest.test' => 'hard_bounce'], $this->suppress->among([self::TO]));
    }

    public function test_the_log_line_after_the_notice_is_not_counted_again(): void
    {
        $pid = $this->message(1, self::TO);
        $this->notice($pid);
        $this->logBounce($pid);
        $this->assertCountedTimes(1);
        $this->assertSame('bounced', $this->statusOf($pid));
    }

    public function test_the_notice_for_an_expired_message_is_not_counted_again(): void
    {
        $pid = $this->message(1, self::TO);
        $this->feed([self::qmgr('4Z1AAA', $pid), 'Nov  7 09:00:02 mail1 postfix/qmgr[1]: 4Z1AAA: from=<bounce+' . $pid . '@bounces.example.com>, status=expired, returned to sender']);
        $this->notice($pid);
        $this->assertCountedTimes(1);
        $this->assertSame('expired', $this->statusOf($pid));
    }

    public function test_a_retry_that_bounces_again_is_counted_again(): void
    {
        $pid = $this->message(1, self::TO);
        $this->logBounce($pid);
        $this->retried($pid, '2026-11-07 11:59:59');
        $this->logBounce($pid, '4Z1BBB', '12:00:00');
        $this->assertCountedTimes(2);
        $this->assertSame('bounced', $this->statusOf($pid));
        $this->notice($pid);
        $this->assertCountedTimes(2);
    }

    public function test_an_old_log_line_read_after_a_retry_does_not_fail_the_new_attempt(): void
    {
        $pid = $this->message(1, self::TO);
        $this->notice($pid);
        $this->retried($pid, '2026-11-07 12:30:00');
        $this->logBounce($pid);
        $this->assertCountedTimes(1);
        $this->assertSame('queued', $this->statusOf($pid));
    }

    public function test_a_notice_for_a_retry_counts_even_when_the_remote_clock_runs_behind(): void
    {
        $pid = $this->message(1, self::TO);
        $this->logBounce($pid);
        $this->retried($pid, '2026-11-07 12:30:00');
        $this->notice($pid);
        $this->assertCountedTimes(2);
        $this->assertSame('bounced', $this->statusOf($pid));
    }

    public function test_a_late_notice_after_a_delivery_still_counts(): void
    {
        $pid = $this->message(1, self::TO);
        $this->feed([self::qmgr('4Z1AAA', $pid), self::smtp('4Z1AAA', self::TO, '2.0.0', 'sent', '250 ok')]);
        $this->notice($pid);
        $this->assertCountedTimes(1);
        $this->assertSame('bounced', $this->statusOf($pid));
    }
}
