<?php // tests/Bounce/DsnIngestTest.php
namespace App\Tests\Bounce;
use App\Mail\Bounce\DsnIngest;

final class DsnIngestTest extends BounceTestCase
{
    private DsnIngest $ingest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ingest = new DsnIngest($this->db, $this->processor);
    }

    private function fixture(string $name, string $pid, string $to, ?string $rcpt = null): string
    {
        return str_replace(['{{PID}}', '{{TO}}', '{{RCPT}}'], [$pid, $to, $rcpt ?? $to], file_get_contents(__DIR__ . "/../fixtures/$name"));
    }

    private function addr(string $pid): string { return "bounce+$pid@bounces.example.com"; }

    public function test_a_real_dsn_marks_the_message_bounced_and_suppresses_the_address(): void
    {
        $pid = $this->message(1, 'ghost@dest.test', 'delivered');
        $res = $this->ingest->handle($this->fixture('dsn-user-unknown.eml', $pid, 'ghost@dest.test'), $this->addr($pid));
        $this->assertSame('recorded', $res);
        $this->assertSame('bounced', $this->statusOf($pid), 'a late bounce overrides an earlier delivered');
        $this->assertSame(['ghost@dest.test' => 'hard_bounce'], $this->suppress->among(['ghost@dest.test']));
        $e = $this->db->one('SELECT * FROM message_events');
        $this->assertSame(['bounced', '5.1.1', 'mx.dest.test', 'hard'], [$e['kind'], $e['dsn'], $e['relay'], $e['type']]);
        $this->assertStringContainsString('550 5.1.1', $e['smtp_reply']);
        $this->assertStringNotContainsString('smtp;', $e['smtp_reply']);
        $this->assertSame('2026-11-07', $this->db->one('SELECT day FROM daily_stats')['day']);
    }

    public function test_a_bounce_longer_than_the_read_limit_still_suppresses_the_address(): void
    {
        $pid = $this->message(1, 'ghost@dest.test', 'delivered');
        $raw = str_replace('--BOUNDARY_dsn_1--', str_repeat("x\n", 3_000_000) . '--BOUNDARY_dsn_1--', $this->fixture('dsn-user-unknown.eml', $pid, 'ghost@dest.test'));
        $this->assertSame('recorded', $this->ingest->handle($raw, $this->addr($pid)));
        $this->assertSame(['ghost@dest.test' => 'hard_bounce'], $this->suppress->among(['ghost@dest.test']));
    }

    public function test_a_complaint_longer_than_the_read_limit_still_suppresses_the_address(): void
    {
        $pid = $this->message(1, 'reader@dest.test', 'delivered');
        $raw = str_replace('Hello there.', str_repeat("x\n", 3_000_000), $this->fixture('arf-abuse.eml', $pid, 'reader@dest.test'));
        $this->assertSame('recorded', $this->ingest->handle($raw, $this->addr($pid)));
        $this->assertArrayHasKey('reader@dest.test', $this->suppress->among(['reader@dest.test']));
    }

    public function test_the_same_dsn_delivered_twice_counts_once(): void
    {
        $pid = $this->message(1, 'ghost@dest.test');
        $raw = $this->fixture('dsn-user-unknown.eml', $pid, 'ghost@dest.test');
        $this->ingest->handle($raw, $this->addr($pid));
        $this->ingest->handle($raw, $this->addr($pid));
        $this->assertSame(1, $this->rows('message_events'));
        $this->assertSame(1, (int) $this->db->one('SELECT bounced FROM daily_stats')['bounced']);
    }

    public function test_forged_bounce_is_ignored_when_the_recipient_differs(): void
    {
        $pid = $this->message(1, 'victim@dest.test');
        $res = $this->ingest->handle($this->fixture('dsn-user-unknown.eml', $pid, 'someone-else@dest.test'), $this->addr($pid));
        $this->assertStringStartsWith('ignored', $res);
        $this->assertSame('queued', $this->statusOf($pid));
        $this->assertSame(0, $this->rows('suppressions'));
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_recipient_match_ignores_case_and_the_rfc822_prefix(): void
    {
        $pid = $this->message(1, 'Ghost@Dest.test');
        $res = $this->ingest->handle($this->fixture('dsn-user-unknown.eml', $pid, 'GHOST@dest.TEST'), $this->addr($pid));
        $this->assertSame('recorded', $res);
    }

    public function test_unknown_token_or_wrong_envelope_address_is_ignored(): void
    {
        $pid = $this->message(1, 'ghost@dest.test');
        $raw = $this->fixture('dsn-user-unknown.eml', $pid, 'ghost@dest.test');
        $this->assertStringStartsWith('ignored', $this->ingest->handle($raw, $this->addr(self::pid(99))));
        $this->assertStringStartsWith('ignored', $this->ingest->handle($raw, 'postmaster@bounces.example.com'));
        $this->assertStringStartsWith('ignored', $this->ingest->handle($raw, ''));
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_the_token_comes_from_the_envelope_not_from_headers_in_the_message(): void
    {
        $victim = $this->message(1, 'victim@dest.test');
        $mine = $this->message(2, 'mine@dest.test');
        // The message body names the victim's message, but it was delivered to a different VERP address.
        $res = $this->ingest->handle($this->fixture('dsn-user-unknown.eml', $victim, 'victim@dest.test'), $this->addr($mine));
        $this->assertStringStartsWith('ignored', $res);
        $this->assertSame('queued', $this->statusOf($victim));
    }

    public function test_out_of_office_is_ignored_even_with_a_matching_token_and_failure_words(): void
    {
        $pid = $this->message(1, 'alice@dest.test');
        $res = $this->ingest->handle($this->fixture('auto-reply-ooo.eml', $pid, 'alice@dest.test'), $this->addr($pid));
        $this->assertStringStartsWith('ignored', $res);
        $this->assertSame('queued', $this->statusOf($pid));
        $this->assertSame(0, $this->rows('suppressions'));
    }

    public function test_a_delay_notice_is_ignored(): void
    {
        $pid = $this->message(1, 'alice@dest.test');
        $res = $this->ingest->handle($this->fixture('dsn-mailbox-full-delayed.eml', $pid, 'alice@dest.test'), $this->addr($pid));
        $this->assertSame('ignored: not a failure', $res);
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_garbage_never_throws(): void
    {
        $pid = $this->message(1, 'alice@dest.test');
        foreach (['', "\n\n", 'not mail', "\xff\xfe\x00\x01", "Content-Type: multipart/report; report-type=delivery-status\n\n--x\n",
                  "Content-Type: multipart/report; report-type=delivery-status; boundary=x\n\n--x\nContent-Type: message/delivery-status\n\nFinal-Recipient: ???\n--x--\n",
                  str_repeat('A', 100)] as $raw) {
            $this->assertStringStartsWith('ignored', $this->ingest->handle($raw, $this->addr($pid)));
        }
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_arf_complaint_suppresses_permanently_and_is_counted(): void
    {
        $pid = $this->message(1, 'grumpy@yahoo.test', 'delivered');
        $res = $this->ingest->handle($this->fixture('arf-abuse.eml', $pid, 'grumpy@yahoo.test'), 'complaints@bounces.example.com');
        $this->assertSame('recorded', $res);
        $this->assertSame(['grumpy@yahoo.test' => 'complaint'], $this->suppress->among(['grumpy@yahoo.test']));
        $this->assertNull($this->db->one('SELECT expires_at FROM suppressions')['expires_at']);
        $this->assertSame('complaint', $this->db->one("SELECT kind FROM message_events")['kind']);
        $this->assertSame(1, (int) $this->db->one('SELECT complaints FROM daily_stats')['complaints']);
        $this->assertSame('delivered', $this->statusOf($pid), 'the delivery itself still happened');
    }

    public function test_only_the_start_of_an_oversized_date_is_read(): void
    {
        $pid = $this->message(1, 'grumpy@yahoo.test', 'delivered');
        // Reading a date is slow on a long run of signs: the whole of this one takes many seconds.
        $date = 'Sat, 7 Nov 2026 09:00:00 +0000' . str_repeat(' ', 300) . str_repeat('+', 250_000);
        $raw = preg_replace('/^Arrival-Date:.*$/m', 'Arrival-Date: ' . $date, $this->fixture('arf-abuse.eml', $pid, 'grumpy@yahoo.test'), 1, $n);
        $this->assertSame(1, $n);
        $this->assertSame('recorded', $this->ingest->handle($raw, 'x@y.test'));
        $this->assertSame('2026-11-07 09:00:00', $this->db->one('SELECT event_at FROM message_events')['event_at']);
    }

    public function test_the_same_complaint_under_new_message_ids_counts_once(): void
    {
        $pid = $this->message(1, 'grumpy@yahoo.test', 'delivered');
        $raw = $this->fixture('arf-abuse.eml', $pid, 'grumpy@yahoo.test');
        foreach (range(1, 3) as $i) {
            $copy = preg_replace('/^Message-ID:.*$/mi', "Message-ID: <replay$i@evil.test>", $raw, 1, $n);
            if ($n === 0) $copy = "Message-ID: <replay$i@evil.test>\n" . $raw;
            $this->assertSame('recorded', $this->ingest->handle($copy, 'x@y.test'));
        }
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM message_events WHERE kind = 'complaint'")['n']);
        $this->assertSame(1, (int) $this->db->one('SELECT complaints FROM daily_stats')['complaints']);
    }

    public function test_arf_replaces_an_earlier_hard_bounce_reason_and_is_idempotent(): void
    {
        $pid = $this->message(1, 'grumpy@yahoo.test');
        $this->suppress->add('grumpy@yahoo.test', 'hard_bounce', 'bounce');
        $raw = $this->fixture('arf-abuse.eml', $pid, 'grumpy@yahoo.test');
        $this->ingest->handle($raw, 'x@y.test');
        $this->ingest->handle($raw, 'x@y.test');
        $this->assertSame(['grumpy@yahoo.test' => 'complaint'], $this->suppress->among(['grumpy@yahoo.test']));
        $this->assertSame(1, (int) $this->db->one('SELECT complaints FROM daily_stats')['complaints']);
    }

    public function test_arf_is_matched_by_the_verp_token_when_the_returned_part_has_no_message_id(): void
    {
        $pid = $this->message(1, 'grumpy@yahoo.test');
        $raw = preg_replace('/^Message-ID: <' . $pid . '@example.com>\n/m', '', $this->fixture('arf-abuse.eml', $pid, 'grumpy@yahoo.test'));
        $raw = str_replace("Original-Mail-From: <bounce+$pid@bounces.example.com>\n", '', $raw);
        $this->assertSame('recorded', $this->ingest->handle($raw, $this->addr($pid)));
        $this->assertSame('ignored: cannot match a message', $this->ingest->handle($raw, 'complaints@bounces.example.com'));
    }

    public function test_arf_with_a_different_original_recipient_is_ignored_but_a_redacted_one_is_accepted(): void
    {
        $pid = $this->message(1, 'grumpy@yahoo.test');
        $this->assertStringStartsWith('ignored', $this->ingest->handle($this->fixture('arf-abuse.eml', $pid, 'grumpy@yahoo.test', 'other@yahoo.test'), 'x@y.test'));
        $this->assertSame(0, $this->rows('suppressions'));
        $redacted = preg_replace('/^Original-Rcpt-To:.*\n/m', '', $this->fixture('arf-abuse.eml', $pid, 'grumpy@yahoo.test'));
        $this->assertSame('recorded', $this->ingest->handle($redacted, 'x@y.test'));
    }

    public function test_non_abuse_feedback_is_ignored(): void
    {
        $pid = $this->message(1, 'grumpy@yahoo.test');
        $raw = str_replace('Feedback-Type: abuse', 'Feedback-Type: not-spam', $this->fixture('arf-abuse.eml', $pid, 'grumpy@yahoo.test'));
        $this->assertSame('ignored: not an abuse report', $this->ingest->handle($raw, 'x@y.test'));
    }
}
