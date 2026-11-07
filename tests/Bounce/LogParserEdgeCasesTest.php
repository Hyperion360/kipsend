<?php // tests/Bounce/LogParserEdgeCasesTest.php
namespace App\Tests\Bounce;

use App\Mail\Bounce\LogParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Timestamps in every shape, delivery-line variants, and lines that must be ignored without a fuss. */
final class LogParserEdgeCasesTest extends TestCase
{
    private const ID = 'msg_0123456789abcdef01234567';
    private const NOW = '2026-11-08 00:00:00 UTC';

    private function parser(string $now = self::NOW, string $tz = 'UTC'): LogParser { return new LogParser(strtotime($now), $tz); }

    private function line(string $msg, string $ts = '2026-11-07T10:00:00+00:00', string $proc = 'smtp', string $qid = 'ABC123def'): string
    {
        return "$ts mx1 postfix/{$proc}[123]: $qid: $msg";
    }

    private function delivery(string $tail, string $to = 'a@dest.test'): string
    {
        return "to=<$to>, relay=mx.dest.test[192.0.2.1]:25, delay=1.2, delays=0.1/0/0.5/0.6, $tail";
    }

    /** The one event a line yields, or a failure. */
    private function one(string $line, ?LogParser $p = null): array
    {
        $r = ($p ?? $this->parser())->parse($line);
        $this->assertCount(1, $r);
        return $r[0];
    }

    private function ts(string $stamp, string $now = self::NOW, string $tz = 'UTC'): ?string
    {
        $r = $this->parser($now, $tz)->parse($this->line('message-id=<' . self::ID . '@h.test>', $stamp));
        return $r[0]['ts'] ?? null;
    }

    // ---- timestamps ----

    /** @return array<string, array{string, string|null}> */
    public static function isoStamps(): array
    {
        return [
            'utc z' => ['2026-11-07T10:00:00Z', '2026-11-07 10:00:00'],
            'offset with colon' => ['2026-11-07T10:00:00+02:00', '2026-11-07 08:00:00'],
            'offset without colon' => ['2026-11-07T10:00:00-0500', '2026-11-07 15:00:00'],
            'fractional seconds' => ['2026-11-07T10:00:00.123456+00:00', '2026-11-07 10:00:00'],
            'no offset reads in the configured zone (utc)' => ['2026-11-07T10:00:00', '2026-11-07 10:00:00'],
            'offset crossing midnight' => ['2026-11-07T01:00:00+03:00', '2026-11-06 22:00:00'],
            'leap day' => ['2028-02-29T23:59:59Z', '2028-02-29 23:59:59'],
            'a date that does not exist rolls forward' => ['2026-02-30T10:00:00Z', '2026-03-02 10:00:00'],
            'a year ahead is kept as written' => ['2030-01-01T00:00:00Z', '2030-01-01 00:00:00'],
        ];
    }

    #[DataProvider('isoStamps')]
    public function test_iso_stamps_become_utc(string $stamp, ?string $utc): void
    {
        $this->assertSame($utc, $this->ts($stamp));
    }

    public function test_an_iso_stamp_without_an_offset_uses_the_configured_zone(): void
    {
        $this->assertSame('2026-11-07 15:00:00', $this->ts('2026-11-07T10:00:00', self::NOW, 'America/New_York'));
        $this->assertSame('2026-11-07 10:00:00', $this->ts('2026-11-07T10:00:00Z', self::NOW, 'America/New_York'), 'an explicit offset wins');
    }

    /** @return array<string, array{string, string, string|null}> */
    public static function syslogStamps(): array
    {
        return [
            'this year' => ['Nov  7 10:00:00', '2026-11-08 00:00:00 UTC', '2026-11-07 10:00:00'],
            'single digit day, single space' => ['Nov 7 10:00:00', '2026-11-08 00:00:00 UTC', '2026-11-07 10:00:00'],
            'two digit day' => ['Nov 17 10:00:00', '2026-11-18 00:00:00 UTC', '2026-11-17 10:00:00'],
            'a december line read in january is last year' => ['Dec 31 23:59:59', '2027-01-01 00:00:10 UTC', '2026-12-31 23:59:59'],
            'a stamp a few hours ahead of now is tolerated' => ['Nov  8 10:00:00', '2026-11-08 00:00:00 UTC', '2026-11-08 10:00:00'],
            'a stamp a full day plus ahead is last year' => ['Nov  9 00:00:01', '2026-11-08 00:00:00 UTC', '2025-11-09 00:00:01'],
            'feb 29 in a leap year' => ['Feb 29 12:00:00', '2028-03-01 00:00:00 UTC', '2028-02-29 12:00:00'],
            'feb 29 read in a non leap year falls back to last year when that was leap' => ['Feb 29 12:00:00', '2029-01-15 00:00:00 UTC', '2028-02-29 12:00:00'],
            'feb 29 when neither this year nor last was leap' => ['Feb 29 12:00:00', '2027-03-15 00:00:00 UTC', null],
            'feb 30 never exists' => ['Feb 30 12:00:00', '2028-03-01 00:00:00 UTC', null],
            'a month that is not a month' => ['Foo  7 10:00:00', '2026-11-08 00:00:00 UTC', null],
            'day 32' => ['Nov 32 10:00:00', '2026-11-08 00:00:00 UTC', null],
            'hour 25' => ['Nov  7 25:00:00', '2026-11-08 00:00:00 UTC', null],
            'minute 61' => ['Nov  7 10:61:00', '2026-11-08 00:00:00 UTC', null],
            'day zero' => ['Nov  0 10:00:00', '2026-11-08 00:00:00 UTC', null],
        ];
    }

    #[DataProvider('syslogStamps')]
    public function test_syslog_stamps_get_a_guessed_year(string $stamp, string $now, ?string $utc): void
    {
        $this->assertSame($utc, $this->ts($stamp, $now));
    }

    public function test_feb_29_is_found_in_last_year_when_that_was_a_leap_year(): void
    {
        $this->assertSame('2028-02-29 12:00:00', $this->ts('Feb 29 12:00:00', '2029-03-01 00:00:00 UTC'));
        $this->assertSame('2028-02-29 12:00:00', $this->ts('Feb 29 12:00:00', '2028-12-01 00:00:00 UTC'));
    }

    public function test_syslog_stamps_are_read_in_the_configured_zone_and_returned_in_utc(): void
    {
        $this->assertSame('2026-11-07 15:00:00', $this->ts('Nov  7 10:00:00', self::NOW, 'America/New_York'));
        $this->assertSame('2026-11-07 08:00:00', $this->ts('Nov  7 10:00:00', self::NOW, 'Europe/Helsinki'));
    }

    public function test_a_stamp_in_the_spring_forward_gap_is_still_an_event(): void
    {
        $this->assertNotNull($this->ts('Mar 14 02:30:00', '2027-03-15 00:00:00 UTC', 'America/New_York'));
    }

    public function test_an_unknown_zone_is_rejected_when_the_parser_is_built(): void
    {
        $this->expectException(\Exception::class);
        new LogParser(null, 'Not/AZone');
    }

    public function test_without_an_injected_clock_the_year_comes_from_the_real_time(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $stamp = $now->modify('-1 hour')->format('M j H:i:s');
        $r = (new LogParser())->parse($this->line('message-id=<' . self::ID . '@h.test>', $stamp));
        $this->assertCount(1, $r);
    }

    // ---- what is ignored ----

    /** @return array<string, array{string}> */
    public static function ignored(): array
    {
        $ts = '2026-11-07T10:00:00Z';
        return [
            'empty' => [''],
            'blank' => ["\n"],
            'not postfix' => ["$ts mx1 sshd[1]: ABC123def: from=<bounce+" . self::ID . "@h.test>, size=1, nrcpt=1 (queue active)"],
            'no queue id' => ["$ts mx1 postfix/smtp[1]: connect from unknown[192.0.2.1]"],
            'a queue id that is too short' => ["$ts mx1 postfix/qmgr[1]: ABCD: from=<bounce+" . self::ID . "@h.test>, size=1, nrcpt=1 (queue active)"],
            'a queue id that is too long' => ["$ts mx1 postfix/qmgr[1]: " . str_repeat('A', 21) . ": from=<bounce+" . self::ID . "@h.test>, size=1, nrcpt=1 (queue active)"],
            'a stamp with no host' => ["$ts postfix/smtp[1]: ABC123def: to=<a@b.test>"],
            'a line with other text after the queue id' => $ts === '' ? [''] : ["$ts mx1 postfix/qmgr[1]: ABC123def: removed"],
            'the sender is not one of ours' => [self::mk('from=<someone@elsewhere.test>, size=10, nrcpt=1 (queue active)')],
            'a bounce sender with a malformed token' => [self::mk('from=<bounce+msg_XYZ@h.test>, size=10, nrcpt=1 (queue active)')],
            'a token one hex digit short' => [self::mk('from=<bounce+msg_0123456789abcdef0123456@h.test>, size=10, nrcpt=1 (queue active)')],
            'a null sender' => [self::mk('from=<>, size=10, nrcpt=1 (queue active)')],
            'a from line that is neither queued nor expired' => [self::mk('from=<bounce+' . self::ID . '@h.test>, status=rejected')],
            'a message id that is not ours' => [self::mk('message-id=<abc@h.test>')],
            'a message id without the host part' => [self::mk('message-id=<' . self::ID . '>')],
            'a notice from the wrong process' => [self::mk('sender non-delivery notification: XYZ789', proc: 'smtp')],
            'a delivery line with no status' => [self::mk('to=<a@dest.test>, relay=r[1]:25, delay=1, delays=1/0/0/0')],
            'a delivery line with an unknown status' => [self::mk('to=<a@dest.test>, relay=r[1]:25, delay=1, delays=1/0/0/0, dsn=2.0.0, status=held (x)')],
            'a delivery line with a malformed dsn and no match' => [self::mk('to=<a@dest.test>, relay=r[1]:25, delay=1, delays=1/0/0/0, dsn=2.0, status=sent (x)')],
            'a bad syslog date' => ['Foo 99 10:00:00 mx1 postfix/smtp[1]: ABC123def: message-id=<' . self::ID . '@h.test>'],
            'an unreadable iso date' => ['2026-13-45T99:00:00Z mx1 postfix/smtp[1]: ABC123def: message-id=<' . self::ID . '@h.test>'],
        ];
    }

    private static function mk(string $msg, string $proc = 'qmgr'): string
    {
        return "2026-11-07T10:00:00Z mx1 postfix/{$proc}[1]: ABC123def: $msg";
    }

    #[DataProvider('ignored')]
    public function test_lines_that_are_not_about_our_mail_yield_nothing(string $line): void
    {
        $this->assertSame([], $this->parser()->parse($line));
    }

    public function test_a_line_over_8192_characters_is_dropped_and_one_at_the_limit_is_read(): void
    {
        $base = $this->line($this->delivery('dsn=4.2.0, status=deferred (x)'));
        $pad = fn(int $total) => $this->line($this->delivery('dsn=4.2.0, status=deferred (' . str_repeat('y', $total - strlen($base) + 1) . ')'));
        $atLimit = $pad(8192);
        $this->assertSame(8192, strlen($atLimit));
        $this->assertCount(1, $this->parser()->parse($atLimit));
        $this->assertSame([], $this->parser()->parse($pad(8193)));
    }

    public function test_trailing_newlines_are_removed_and_inner_ones_are_not_expected(): void
    {
        $line = $this->line($this->delivery('dsn=2.0.0, status=sent (ok)'));
        $this->assertCount(1, $this->parser()->parse($line . "\r\n"));
        $this->assertCount(1, $this->parser()->parse($line . "\n\n"));
    }

    // ---- link lines ----

    public function test_the_process_name_may_carry_a_prefix_and_a_hyphen(): void
    {
        $line = '2026-11-07T10:00:00Z mx1 postfix-out/smtp[99]: ABC123def: ' . $this->delivery('dsn=2.0.0, status=sent (ok)');
        $this->assertSame('sent', $this->one($line)['kind']);
        $line = '2026-11-07T10:00:00Z mx1 postfix/lmtp-int: ABC123def: ' . $this->delivery('dsn=2.0.0, status=sent (ok)');
        $this->assertSame('sent', $this->one($line)['kind'], 'the pid is optional');
    }

    public function test_the_sender_token_is_matched_case_insensitively_and_returned_lowercase(): void
    {
        $e = $this->one($this->line('from=<BOUNCE+' . strtoupper(self::ID) . '@h.test>, size=10, nrcpt=1 (queue active)', proc: 'qmgr'));
        $this->assertSame(['link', self::ID, 'from'], [$e['type'], $e['public_id'], $e['via']]);
    }

    public function test_a_message_id_link_names_the_queue_id_and_time(): void
    {
        $e = $this->one($this->line('message-id=<' . self::ID . '@mail.h.test>', proc:  'cleanup'));
        $this->assertSame(['link', 'ABC123def', self::ID, '2026-11-07 10:00:00', 'message-id'], [$e['type'], $e['qid'], $e['public_id'], $e['ts'], $e['via']]);
    }

    public function test_an_expired_sender_line_gives_a_link_and_a_synthetic_expiry_outcome(): void
    {
        $r = $this->parser()->parse($this->line('from=<bounce+' . self::ID . '@h.test>, status=expired, returned to sender', proc: 'qmgr'));
        $this->assertSame(['link', 'outcome'], array_column($r, 'type'));
        $o = $r[1];
        $this->assertSame(['expired', '4.4.7', self::ID, null, null, null], [$o['kind'], $o['dsn'], $o['public_id'], $o['to'], $o['orig_to'], $o['relay']]);
        $this->assertStringContainsString('expired', $o['reply']);
    }

    public function test_a_non_delivery_notice_is_recognised_only_from_the_bounce_daemon(): void
    {
        $e = $this->one($this->line('sender non-delivery notification: DEF456abc', proc: 'bounce'));
        $this->assertSame(['notice', 'ABC123def', '2026-11-07 10:00:00'], [$e['type'], $e['qid'], $e['ts']]);
    }

    // ---- delivery lines ----

    public function test_a_sent_line_carries_address_relay_and_reply(): void
    {
        $e = $this->one($this->line($this->delivery('dsn=2.0.0, status=sent (250 2.0.0 OK queued as XYZ)', 'Ann@Dest.Test')));
        $this->assertSame(['sent', 'ann@dest.test', null, '2.0.0', 'mx.dest.test', '250 2.0.0 OK queued as XYZ', null], [$e['kind'], $e['to'], $e['orig_to'], $e['dsn'], $e['relay'], $e['reply'], $e['public_id']]);
    }

    public function test_orig_to_and_conn_use_are_optional_parts(): void
    {
        $msg = 'to=<Real@Dest.test>, orig_to=<Alias@Dest.test>, relay=mx.dest.test[192.0.2.1]:25, conn_use=3, delay=1, delays=1/0/0/0, dsn=2.0.0, status=sent (ok)';
        $e = $this->one($this->line($msg));
        $this->assertSame(['real@dest.test', 'alias@dest.test'], [$e['to'], $e['orig_to']]);
        $e = $this->one($this->line('to=<a@d.test>, orig_to=<>, relay=r[1]:25, delay=1, delays=1/0/0/0, dsn=2.0.0, status=sent (ok)'));
        $this->assertNull($e['orig_to']);
    }

    public function test_a_line_without_a_dsn_still_parses_with_a_null_dsn(): void
    {
        $e = $this->one($this->line($this->delivery('status=deferred (connect to mx[192.0.2.1]:25: Connection timed out)')));
        $this->assertSame(['deferred', null], [$e['kind'], $e['dsn']]);
        $this->assertStringContainsString('Connection timed out', $e['reply']);
    }

    public function test_relay_none_and_odd_relays_are_reduced_to_a_host_or_null(): void
    {
        foreach (['none' => null, 'mx.dest.test[192.0.2.1]:25' => 'mx.dest.test', 'local' => 'local', '127.0.0.1[127.0.0.1]:10025' => '127.0.0.1', 'private/dovecot-lmtp' => 'private/dovecot-lmtp'] as $relay => $host) {
            $e = $this->one($this->line("to=<a@d.test>, relay=$relay, delay=1, delays=1/0/0/0, dsn=5.1.1, status=bounced (no)"));
            $this->assertSame($host, $e['relay'], $relay);
        }
    }

    public function test_a_missing_or_empty_reply_is_null(): void
    {
        $this->assertNull($this->one($this->line($this->delivery('dsn=2.0.0, status=sent')))['reply']);
        $this->assertNull($this->one($this->line($this->delivery('dsn=2.0.0, status=sent ()')))['reply']);
    }

    public function test_a_reply_keeps_its_own_parentheses_and_commas(): void
    {
        $e = $this->one($this->line($this->delivery('dsn=5.7.1, status=bounced (host mx said: 550 5.7.1 blocked (see https://x.test/a,b))')));
        $this->assertSame('host mx said: 550 5.7.1 blocked (see https://x.test/a,b)', $e['reply']);
    }

    public function test_every_status_word_is_read(): void
    {
        foreach (['sent', 'deferred', 'bounced', 'expired'] as $s) {
            $this->assertSame($s, $this->one($this->line($this->delivery("dsn=4.0.0, status=$s (x)")))['kind']);
        }
    }

    public function test_a_long_reply_is_cut_to_512_bytes_without_splitting_a_character(): void
    {
        $ascii = $this->one($this->line($this->delivery('dsn=4.2.0, status=deferred (' . str_repeat('a', 600) . ')')))['reply'];
        $this->assertSame(512, strlen($ascii));
        $multi = $this->one($this->line($this->delivery('dsn=4.2.0, status=deferred (' . str_repeat("\u{00e9}", 300) . ')')))['reply'];
        $this->assertSame(512, strlen($multi));
        $odd = $this->one($this->line($this->delivery('dsn=4.2.0, status=deferred (a' . str_repeat("\u{00e9}", 300) . ')')))['reply'];
        $this->assertSame(511, strlen($odd), 'the cut backs up rather than splitting the last character');
        $this->assertTrue(mb_check_encoding($odd, 'UTF-8'));
        $four = $this->one($this->line($this->delivery('dsn=4.2.0, status=deferred (' . str_repeat("\u{1F600}", 200) . ')')))['reply'];
        $this->assertTrue(mb_check_encoding($four, 'UTF-8'));
        $this->assertSame(512, strlen($four));
    }

    public function test_a_reply_of_exactly_512_bytes_is_kept_whole(): void
    {
        $r = $this->one($this->line($this->delivery('dsn=4.2.0, status=deferred (' . str_repeat('b', 512) . ')')))['reply'];
        $this->assertSame(512, strlen($r));
    }

    public function test_dsn_digits_are_limited_to_three_in_the_last_two_places(): void
    {
        $this->assertSame('5.7.510', $this->one($this->line($this->delivery('dsn=5.7.510, status=bounced (x)')))['dsn']);
        $this->assertSame([], $this->parser()->parse($this->line($this->delivery('dsn=5.7.5100, status=bounced (x)'))));
        $this->assertSame([], $this->parser()->parse($this->line($this->delivery('dsn=10.0.0, status=bounced (x)'))));
    }

    public function test_every_event_is_stamped_with_the_converted_utc_time(): void
    {
        $e = $this->one($this->line($this->delivery('dsn=2.0.0, status=sent (ok)'), '2026-11-07T10:00:00-0800'));
        $this->assertSame('2026-11-07 18:00:00', $e['ts']);
    }
}
