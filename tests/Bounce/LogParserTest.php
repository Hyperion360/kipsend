<?php // tests/Bounce/LogParserTest.php
namespace App\Tests\Bounce;
use App\Mail\Bounce\LogParser;
use PHPUnit\Framework\TestCase;

final class LogParserTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/postfix-mail.log';
    private LogParser $p;

    protected function setUp(): void
    {
        $this->p = new LogParser(strtotime('2026-11-08 00:00:00 UTC'));
    }

    /** @return list<array<string,mixed>> */
    private function all(): array
    {
        $out = [];
        foreach (file(self::FIXTURE) as $line) array_push($out, ...$this->p->parse($line));
        return $out;
    }

    /** @return array<string,mixed> */
    private function outcome(string $qid, ?string $to = null): array
    {
        foreach ($this->all() as $e) {
            if ($e['type'] === 'outcome' && $e['qid'] === $qid && ($to === null || $e['to'] === $to)) return $e;
        }
        $this->fail("no outcome for $qid");
    }

    public function test_fixture_has_enough_lines(): void
    {
        $this->assertGreaterThanOrEqual(25, count(file(self::FIXTURE)));
    }

    public function test_qmgr_from_links_queue_id_to_public_id(): void
    {
        $e = $this->p->parse('Nov  7 09:00:01 mail1 postfix/qmgr[811]: 4F3A21B0C1: from=<bounce+msg_000000000000000000000001@bounces.example.com>, size=2214, nrcpt=1 (queue active)');
        $this->assertSame([['type' => 'link', 'qid' => '4F3A21B0C1', 'public_id' => 'msg_000000000000000000000001', 'ts' => '2026-11-07 09:00:01', 'via' => 'from']], $e);
    }

    /** With enable_long_queue_ids Postfix builds the id from the time and the queue file's inode number. */
    public function test_long_queue_ids_are_read_up_to_the_largest_inode(): void
    {
        // 6 characters of seconds, 4 of microseconds, "z", then up to 12 for a 64-bit inode.
        foreach (['4YBzK91k2Mz9rPn', '4YBzK91k2Mz9rPnB7xQ2mKd'] as $qid) {
            $e = $this->p->parse("Nov  7 09:00:01 mail1 postfix/qmgr[811]: $qid: from=<bounce+msg_000000000000000000000001@bounces.example.com>, size=2214, nrcpt=1 (queue active)");
            $this->assertSame([$qid], array_column($e, 'qid'), $qid);
        }
    }

    /** "NOQUEUE" looks like a queue id, and the sender in a refusal is the one a stranger chose. */
    public function test_a_refused_sender_says_nothing_about_our_message(): void
    {
        $from = 'bounce+msg_000000000000000000000001@bounces.example.com';
        $this->assertSame([], $this->p->parse("Nov  7 09:00:01 mail1 postfix/smtpd[9]: NOQUEUE: reject: RCPT from unknown[203.0.113.9]: 554 5.7.1 <$from>: Sender address rejected: Access denied; from=<$from> to=<x@bounces.example.com> proto=ESMTP helo=<x>"));
    }

    public function test_cleanup_message_id_is_a_fallback_link(): void
    {
        $e = $this->p->parse('Nov  7 09:00:01 mail1 postfix/cleanup[810]: 4F3A21B0C1: message-id=<msg_000000000000000000000001@example.com>');
        $this->assertSame('message-id', $e[0]['via']);
        $this->assertSame('msg_000000000000000000000001', $e[0]['public_id']);
    }

    public function test_foreign_message_id_and_foreign_sender_are_not_links(): void
    {
        $this->assertSame([], $this->p->parse('Nov  7 09:05:12 mail1 postfix/cleanup[810]: 6B8C44D1E3: message-id=<2026@mail1.example.com>'));
        $this->assertSame([], $this->p->parse('Nov  7 09:05:12 mail1 postfix/qmgr[811]: 6B8C44D1E3: from=<root@mail1.example.com>, size=100, nrcpt=1 (queue active)'));
    }

    public function test_sent_line_from_gmail(): void
    {
        $e = $this->outcome('4F3A21B0C1');
        $this->assertSame('sent', $e['kind']);
        $this->assertSame('alice@gmail.com', $e['to']);
        $this->assertSame('2.0.0', $e['dsn']);
        $this->assertSame('gmail-smtp-in.l.google.com', $e['relay']);
        $this->assertStringStartsWith('250 2.0.0 OK', $e['reply']);
    }

    public function test_gmail_user_unknown(): void
    {
        $e = $this->outcome('5A7B33C0D2');
        $this->assertSame('bounced', $e['kind']);
        $this->assertSame('5.1.1', $e['dsn']);
        $this->assertStringContainsString('550-5.1.1 The email account that you tried to reach does not exist', $e['reply']);
        $this->assertLessThanOrEqual(512, strlen($e['reply']));
    }

    public function test_provider_style_replies_carry_the_right_dsn(): void
    {
        $this->assertSame('5.2.2', $this->outcome('7C9D55E2F4')['dsn']);
        $this->assertSame('5.7.1', $this->outcome('8DAE66F305')['dsn']);
        $this->assertSame('5.1.10', $this->outcome('9EBF77A416')['dsn']);
        $this->assertSame('5.7.9', $this->outcome('AFC088B527')['dsn']);
        $this->assertSame('4.7.0', $this->outcome('C1E2AAD749')['dsn']);
        $this->assertSame('4.2.2', $this->outcome('D2F3BBE85A')['dsn']);
        $this->assertSame('5.2.1', $this->outcome('2748AA2DAF')['dsn']);
    }

    public function test_iso_timestamps_are_converted_to_utc(): void
    {
        $this->assertSame('2026-11-07 09:15:02', $this->outcome('9EBF77A416')['ts']);
        $e = $this->p->parse('2026-11-07T04:15:02-05:00 mail1 postfix/smtp[1]: ABCDEF1234: to=<a@b.test>, relay=mx.b.test[1.2.3.4]:25, delay=1, delays=1/0/0/0, dsn=2.0.0, status=sent (ok)');
        $this->assertSame('2026-11-07 09:15:02', $e[0]['ts']);
    }

    public function test_no_such_domain_from_postfix_error(): void
    {
        $e = $this->outcome('B0D199C638');
        $this->assertSame('5.4.4', $e['dsn']);
        $this->assertNull($e['relay']);
        $this->assertStringContainsString('Host or domain name not found', $e['reply']);
    }

    public function test_deferred_connect_timeout_has_a_4_4_x_dsn(): void
    {
        $e = $this->outcome('E304CCF96B', 'hank@slow-mx.test');
        $this->assertSame('deferred', $e['kind']);
        $this->assertSame('4.4.1', $e['dsn']);
        $this->assertNull($e['relay']);
        $this->assertStringContainsString('Connection timed out', $e['reply']);
    }

    public function test_expired_line_gives_a_link_and_an_expired_outcome(): void
    {
        $e = $this->p->parse('Nov  7 21:40:00 mail1 postfix/qmgr[811]: E304CCF96B: from=<bounce+msg_000000000000000000000010@bounces.example.com>, status=expired, returned to sender');
        $this->assertSame(['link', 'outcome'], array_column($e, 'type'));
        $this->assertSame('expired', $e[1]['kind']);
        $this->assertSame('msg_000000000000000000000010', $e[1]['public_id']);
    }

    public function test_bounce_daemon_notification(): void
    {
        $e = $this->p->parse('Nov  7 09:05:12 mail1 postfix/bounce[822]: 5A7B33C0D2: sender non-delivery notification: 6B8C44D1E3');
        $this->assertSame('notice', $e[0]['type']);
        $this->assertSame('5A7B33C0D2', $e[0]['qid']);
    }

    public function test_plus_tags_orig_to_conn_use_and_prefix_variants(): void
    {
        $e = $this->outcome('F415DDFA7C');
        $this->assertSame('ivy+news@gmail.com', $e['to']);
        $this->assertSame('ivy+news@alias.example.org', $e['orig_to']);
        $this->assertSame('sent', $e['kind']);
    }

    public function test_multi_recipient_queue_entry_gives_one_outcome_per_recipient(): void
    {
        $got = array_values(array_filter($this->all(), fn($e) => $e['qid'] === '1637FF1C9E' && $e['type'] === 'outcome'));
        $this->assertSame(['kim@gmail.com', 'lee@yahoo.com'], array_column($got, 'to'));
        $this->assertSame(['sent', 'bounced'], array_column($got, 'kind'));
    }

    public function test_lmtp_lines_parse_too(): void
    {
        $this->assertSame('dovecot', $this->outcome('0526EE0B8D')['relay']);
    }

    public function test_long_reply_is_truncated_to_512_bytes(): void
    {
        $line = 'Nov  7 09:05:12 mail1 postfix/smtp[821]: 5A7B33C0D2: to=<a@b.test>, relay=mx.b.test[1.2.3.4]:25, delay=1, delays=1/0/0/0, dsn=5.1.1, status=bounced (' . str_repeat('é', 600) . ')';
        $e = $this->p->parse($line);
        $this->assertLessThanOrEqual(512, strlen($e[0]['reply']));
        $this->assertTrue(mb_check_encoding($e[0]['reply'], 'UTF-8'));
    }

    public function test_year_rolls_back_for_december_lines_read_in_january(): void
    {
        $p = new LogParser(strtotime('2027-01-02 00:00:00 UTC'));
        $e = $p->parse('Dec 31 23:59:59 mail1 postfix/smtp[1]: ABCDEF1234: to=<a@b.test>, relay=mx.b.test[1.2.3.4]:25, delay=1, delays=1/0/0/0, dsn=2.0.0, status=sent (ok)');
        $this->assertSame('2026-12-31 23:59:59', $e[0]['ts']);
    }

    private const FEB29 = 'Feb 29 10:00:00 mail1 postfix/smtp[1]: ABCDEF1234: to=<a@b.test>, relay=mx.b.test[1.2.3.4]:25, delay=1, delays=1/0/0/0, dsn=2.0.0, status=sent (ok)';

    public function test_feb_29_stamp_resolves_to_the_leap_year_in_the_current_year(): void
    {
        $e = (new LogParser(strtotime('2028-03-01 00:00:00 UTC')))->parse(self::FEB29);
        $this->assertSame('2028-02-29 10:00:00', $e[0]['ts']);
    }

    public function test_feb_29_stamp_read_in_a_non_leap_year_falls_back_to_last_year(): void
    {
        $e = (new LogParser(strtotime('2029-01-10 00:00:00 UTC')))->parse(self::FEB29);
        $this->assertSame('2028-02-29 10:00:00', $e[0]['ts']);
    }

    public function test_feb_29_stamp_with_no_leap_year_in_reach_is_rejected(): void
    {
        $this->assertSame([], (new LogParser(strtotime('2027-03-05 00:00:00 UTC')))->parse(self::FEB29));
    }

    public function test_unrelated_and_malformed_lines_are_ignored_without_exceptions(): void
    {
        foreach ([
            '', "\n", 'garbage', 'Nov  7 10:20:00 mail1 postfix/smtpd[900]: connect from unknown[198.51.100.9]',
            'Nov  7 10:20:02 mail1 dovecot: imap-login: Login: user=<jack>',
            'Nov  7 10:20:05 mail1 postfix/smtp[835]: 3859BB3EB0: to=<broken line without status',
            'Nov 99 99:99:99 mail1 postfix/smtp[1]: ABCDEF1234: to=<a@b.test>, relay=x, delay=1, delays=1/0/0/0, dsn=2.0.0, status=sent (ok)',
            "\xff\xfe binary \x00",
        ] as $line) {
            $this->assertSame([], $this->p->parse($line), $line);
        }
    }

    public function test_whole_fixture_parses_without_exceptions(): void
    {
        $types = array_count_values(array_column($this->all(), 'type'));
        $this->assertGreaterThan(10, $types['outcome']);
        $this->assertGreaterThan(10, $types['link']);
        $this->assertSame(1, $types['notice']);
    }

    public function test_a_local_time_inside_the_spring_forward_gap_is_not_dropped(): void
    {
        $line = 'Mar  8 02:30:03 mail1 postfix/smtp[820]: 4F3A21B0C1: to=<alice@gmail.com>, relay=mx.test[192.0.2.1]:25, delay=1, delays=0/0/0/1, dsn=2.0.0, status=sent (250 OK)';
        $p = new LogParser(strtotime('2026-03-09 00:00:00 UTC'), 'America/New_York');
        $e = $p->parse($line);
        $this->assertCount(1, $e, '02:30 does not exist on that night, but the event happened');
        $this->assertSame('2026-03-08 07:30:03', $e[0]['ts'], 'PHP reads the gap time as 03:30 EDT, which is 07:30 UTC');
    }

    public function test_impossible_syslog_dates_are_still_rejected_in_a_local_zone(): void
    {
        $p = new LogParser(strtotime('2026-03-09 00:00:00 UTC'), 'America/New_York');
        $this->assertSame([], $p->parse('Feb 30 10:00:03 mail1 postfix/smtp[820]: 4F3A21B0C1: to=<a@gmail.com>, relay=mx.test[192.0.2.1]:25, delay=1, dsn=2.0.0, status=sent (250 OK)'));
        $this->assertSame([], $p->parse('Mar  8 25:00:03 mail1 postfix/smtp[820]: 4F3A21B0C1: to=<a@gmail.com>, relay=mx.test[192.0.2.1]:25, delay=1, dsn=2.0.0, status=sent (250 OK)'));
    }
}
