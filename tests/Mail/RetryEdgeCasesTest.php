<?php // tests/Mail/RetryEdgeCasesTest.php
namespace App\Tests\Mail;

use App\Mail\{Retry, Sendmail, Suppressions};
use App\Dashboard\SendingHealth;
use App\Ops\{Settings, WarmUp};
use App\Tests\Ops\OpsTestCase;

/** Which messages may be retried, the order of the gates, and what a failed hand-off or a failed write leaves behind. */
final class RetryEdgeCasesTest extends OpsTestCase
{
    private const RAW = "From: hi@example.com\r\nTo: ann@dest.test\r\nSubject: Hello\r\n\r\nBody\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        (new Settings($this->db))->set('warmup_cap', 'off');
    }

    private function retryer(?string $binary = null): Retry
    {
        return new Retry($this->db, new Suppressions($this->db), new Sendmail($binary ?? dirname(__DIR__, 2) . '/bin/fake-sendmail'));
    }

    public function testAcsRetryRefuses(): void
    {
        $pid = $this->stored();
        $acs = new \App\Provider\ProviderConfig('acs', null, null, 'kipsend', 'https://kip.communication.azure.com', 'a2V5', 'topsecret');
        $r = (new Retry($this->db, new Suppressions($this->db), new Sendmail('/usr/bin/true'), $acs))->retry($pid);
        $this->assertFalse($r['ok']);
        $this->assertSame(Retry::ACS_RETRY_BLOCKER, $r['message']);
        $this->assertSame('failed', $this->statusOf($pid), 'the message was left exactly as it was');
        $this->assertSame([], glob($this->spool . '/*.eml'), 'nothing was handed to any transport');
    }

    /** A failed message with a stored copy; returns its public id. */
    private function stored(string $status = 'failed', string $to = 'ann@dest.test', ?int $keyId = null, ?string $raw = self::RAW): string
    {
        $id = $this->msg($this->stamp(-60), $status, $keyId, 1, $to);
        $this->db->query('UPDATE messages SET raw_message = ? WHERE id = ?', [$raw, $id]);
        return $this->db->one('SELECT public_id FROM messages WHERE id = ?', [$id])['public_id'];
    }

    private function key(): int
    {
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, daily_limit, created_at) VALUES ('k', 'ks_aaaaaa', ?, 10, '2026-01-01 00:00:00')", [bin2hex(random_bytes(8))]);
        return (int) $this->db->lastInsertId();
    }

    private function statusOf(string $pid): string { return $this->db->one('SELECT status FROM messages WHERE public_id = ?', [$pid])['status']; }

    private function failingSendmail(string $text = 'spool is full'): string
    {
        $bin = $this->spool . '/failing-sendmail';
        file_put_contents($bin, "#!/bin/sh\ncat >/dev/null\necho '$text' >&2\nexit 75\n");
        chmod($bin, 0755);
        return $bin;
    }

    // ---- blocker(): pure rules ----

    /** @return array<string, array{string, bool}> */
    public static function statuses(): array
    {
        return [
            'queued' => ['queued', false], 'sent' => ['sent', false], 'delivered' => ['delivered', false], 'suppressed' => ['suppressed', false],
            'deferred' => ['deferred', false], 'failed' => ['failed', true], 'expired' => ['expired', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statuses')]
    public function test_only_failed_and_expired_pass_the_status_gate_when_nothing_else_is_wrong(string $status, bool $retryable): void
    {
        $blocker = Retry::blocker(['status' => $status, 'detail' => null, 'has_raw' => 1], []);
        $this->assertSame($retryable, $blocker === null);
    }

    public function test_a_bounce_is_retryable_only_when_a_bounce_event_is_about_policy_or_temporary(): void
    {
        $m = ['status' => 'bounced', 'detail' => null, 'has_raw' => 1];
        $hard = ['kind' => 'bounced', 'type' => 'hard', 'reputation' => 0];
        $policy = ['kind' => 'bounced', 'type' => 'hard', 'reputation' => 1];
        $soft = ['kind' => 'bounced', 'type' => 'soft', 'reputation' => 0];
        $deferredPolicy = ['kind' => 'deferred', 'type' => 'soft', 'reputation' => 1];

        $this->assertNotNull(Retry::blocker($m, []), 'no events at all: nothing says it may clear');
        $this->assertNotNull(Retry::blocker($m, [$hard]));
        $this->assertNotNull(Retry::blocker($m, [$deferredPolicy]), 'a deferral is not a bounce');
        $this->assertNull(Retry::blocker($m, [$policy]));
        $this->assertNull(Retry::blocker($m, [$soft]));
        $this->assertNull(Retry::blocker($m, [$hard, $policy]), 'one policy bounce among hard ones is enough');
        $this->assertNull(Retry::blocker($m, [['kind' => 'bounced', 'type' => 'hard', 'reputation' => '1']]), 'the column can arrive as a string');
    }

    public function test_the_dead_domain_rule_and_the_missing_copy_rule_apply_in_that_order(): void
    {
        $dead = Retry::blocker(['status' => 'failed', 'detail' => 'recipient_domain_invalid', 'has_raw' => 0], []);
        $this->assertStringContainsString('cannot receive mail', (string) $dead);
        $gone = Retry::blocker(['status' => 'failed', 'detail' => 'sendmail exited 75', 'has_raw' => 0], []);
        $this->assertStringContainsString('stored copy', (string) $gone);
        foreach ([0, '0', null, ''] as $falsy) {
            $this->assertNotNull(Retry::blocker(['status' => 'failed', 'has_raw' => $falsy], []));
        }
        $this->assertNull(Retry::blocker(['status' => 'failed', 'has_raw' => '1'], []), 'detail may be absent altogether');
    }

    // ---- retry(): the gates ----

    public function test_a_retry_of_a_failed_message_sends_the_stored_bytes_and_queues_one_placeholder_event(): void
    {
        $pid = $this->stored();
        $r = $this->retryer()->retry($pid);
        $this->assertTrue($r['ok']);
        $this->assertSame('queued', $this->statusOf($pid));
        $files = glob($this->spool . '/*.eml');
        $this->assertCount(1, $files);
        $this->assertStringContainsString("-f bounce+$pid@bounces.example.com -- ann@dest.test", file_get_contents($files[0]));
        $this->assertStringContainsString("Subject: Hello\r\n\r\nBody", file_get_contents($files[0]));
        $event = $this->db->one("SELECT * FROM message_events WHERE kind = 'queued'");
        $this->assertStringStartsWith('retry-', $event['queue_id']);
        $this->assertSame('ann@dest.test', $event['recipient']);
        $this->assertNull($this->db->one('SELECT detail FROM messages WHERE public_id = ?', [$pid])['detail'], 'the old failure text is cleared');
    }

    public function test_a_retry_on_a_fresh_install_is_held_to_the_configured_warm_up_start(): void
    {
        $this->db->query("DELETE FROM settings WHERE \"key\" = 'warmup_cap'");
        $pid = $this->stored();
        $this->db->query('UPDATE messages SET created_at = ? WHERE public_id = ?', ['2026-01-01 00:00:00', $pid]);
        // Retry reads the real clock for "today", so the row that uses up the cap must be from today in real time.
        $other = $this->stored('sent', 'bob@dest.test');
        $this->db->query('UPDATE messages SET created_at = ? WHERE public_id = ?', [gmdate('Y-m-d H:i:s'), $other]);
        $c = new \Kip\Container();
        $c->instance(\Kip\Database::class, $this->db);
        $c->instance(Sendmail::class, new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'));
        $r = \App\Mail\SendServiceFactory::retry($c, ['warmup_start' => 1])->retry($pid);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('warm-up limit of 1 ', $r['message']);
    }

    public function test_a_message_sent_with_no_key_row_can_still_be_retried(): void
    {
        $this->assertTrue($this->retryer()->retry($this->stored('failed', 'ann@dest.test', null))['ok']);
    }

    public function test_the_second_retry_of_the_same_message_is_refused_because_it_is_already_queued(): void
    {
        $pid = $this->stored();
        $this->assertTrue($this->retryer()->retry($pid)['ok']);
        $again = $this->retryer()->retry($pid);
        $this->assertFalse($again['ok']);
        $this->assertStringContainsString('Only failed', $again['message']);
        $this->assertCount(1, glob($this->spool . '/*.eml'), 'one hand-off, not two');
    }

    public function test_an_unknown_id_and_an_empty_id_are_refused_politely(): void
    {
        foreach (['msg_nope', ''] as $id) {
            $r = $this->retryer()->retry($id);
            $this->assertFalse($r['ok']);
            $this->assertStringContainsString('does not exist', $r['message']);
        }
    }

    public function test_suppression_is_checked_case_insensitively_and_an_expired_one_does_not_block(): void
    {
        $pid = $this->stored('failed', 'Ann@Dest.test');
        $sup = new Suppressions($this->db);
        $sup->addPermanent('ann@dest.test', 'complaint', 'test');
        $r = $this->retryer()->retry($pid);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('suppression list', $r['message']);
        $this->assertSame('failed', $this->statusOf($pid));

        $sup->add('ann@dest.test', 'soft_bounce', 'test', null, null, gmdate('Y-m-d H:i:s', time() - 5));
        $this->assertTrue($this->retryer()->retry($pid)['ok']);
    }

    public function test_each_gate_refuses_in_turn_and_changes_nothing(): void
    {
        $pid = $this->stored('failed', 'ann@dest.test', $this->key());
        $before = fn() => [$this->statusOf($pid), (int) $this->db->one('SELECT COUNT(*) n FROM message_events')['n'], glob($this->spool . '/*.eml')];
        $snapshot = $before();

        $this->db->query("UPDATE domains SET status = 'pending'");
        $this->assertStringContainsString('not active', $this->retryer()->retry($pid)['message']);
        $this->db->query("UPDATE domains SET status = 'active', paused_at = '2026-11-07 10:00:00'");
        $this->assertStringContainsString('domain is paused', $this->retryer()->retry($pid)['message']);
        $this->db->query("UPDATE domains SET paused_at = NULL");
        $this->db->query("UPDATE api_keys SET paused_at = '2026-11-07 10:00:00'");
        $this->assertStringContainsString('API key', $this->retryer()->retry($pid)['message']);
        $this->db->query("UPDATE api_keys SET paused_at = NULL, revoked_at = '2026-11-07 10:00:00'");
        $this->assertStringContainsString('revoked', $this->retryer()->retry($pid)['message']);

        $this->assertSame($snapshot, $before());
    }

    public function test_a_revoked_key_is_reported_before_a_paused_one(): void
    {
        $pid = $this->stored('failed', 'ann@dest.test', $this->key());
        $this->db->query("UPDATE api_keys SET paused_at = '2026-11-07 10:00:00', revoked_at = '2026-11-07 10:00:00'");
        $this->assertStringContainsString('revoked', $this->retryer()->retry($pid)['message']);
    }

    public function test_the_warm_up_cap_allows_the_last_slot_and_refuses_the_one_after(): void
    {
        $pid = $this->stored(); // a failed row does not count against the cap
        // Retry reads the real clock for "today", so this row must be created today in real time too.
        $this->db->query('UPDATE messages SET created_at = ? WHERE public_id = ?', [gmdate('Y-m-d H:i:s'), $pid]);
        (new Settings($this->db))->set('warmup_cap', '3');
        $this->msg(gmdate('Y-m-d H:i:s'), 'delivered');
        $this->msg(gmdate('Y-m-d H:i:s'), 'queued');
        $this->assertTrue($this->retryer()->retry($pid)['ok'], 'two used, the third slot is ours');

        $pid2 = $this->stored('failed', 'bob@dest.test');
        $r = $this->retryer()->retry($pid2);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('limit of 3', $r['message']);
        $this->assertSame('failed', $this->statusOf($pid2));
    }

    public function test_retrying_older_messages_uses_up_todays_warm_up_cap(): void
    {
        (new Settings($this->db))->set('warmup_cap', '1');
        // A count left over from an earlier day says nothing about today.
        (new Settings($this->db))->set(WarmUp::RETRIES, '9', time() - 2 * 86400);
        $old = gmdate('Y-m-d H:i:s', time() - 3 * 86400);
        [$first, $second] = [$this->stored(), $this->stored('failed', 'bob@dest.test')];
        $this->db->query('UPDATE messages SET created_at = ?', [$old]);

        $this->assertTrue($this->retryer()->retry($first)['ok']);
        $this->assertSame(1, WarmUp::sentToday($this->db, time()));
        $this->assertSame(1, (new SendingHealth($this->db))->load(50)['warmup']['used'], 'the settings page shows the same number');
        $r = $this->retryer()->retry($second);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('limit of 1', $r['message']);
        $this->assertCount(1, glob($this->spool . '/*.eml'));
    }

    public function test_an_old_retry_the_mail_server_refuses_gives_its_slot_back(): void
    {
        $pid = $this->stored();
        $this->db->query('UPDATE messages SET created_at = ?', [gmdate('Y-m-d H:i:s', time() - 3 * 86400)]);
        $this->assertFalse($this->retryer($this->failingSendmail())->retry($pid)['ok']);
        $this->assertSame(0, WarmUp::sentToday($this->db, time()));
    }

    public function test_a_retry_of_todays_failed_message_is_counted_once(): void
    {
        $pid = $this->stored();
        $this->db->query('UPDATE messages SET created_at = ?', [gmdate('Y-m-d H:i:s')]);
        $this->assertTrue($this->retryer()->retry($pid)['ok']);
        $this->assertSame(1, WarmUp::sentToday($this->db, time()));
    }

    public function test_a_refused_retry_of_todays_expired_message_keeps_the_first_send_counted(): void
    {
        $pid = $this->stored('expired');
        $this->db->query('UPDATE messages SET created_at = ?', [gmdate('Y-m-d H:i:s')]);
        $this->assertFalse($this->retryer($this->failingSendmail())->retry($pid)['ok']);
        $this->assertSame(1, WarmUp::sentToday($this->db, time()), 'the first send did leave');
    }

    // ---- failure paths ----

    public function test_a_failed_hand_off_marks_the_message_failed_again_with_the_reason_cut_to_300(): void
    {
        $pid = $this->stored();
        $r = $this->retryer($this->failingSendmail(str_repeat('z', 400)))->retry($pid);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('did not accept', $r['message']);
        $this->assertLessThanOrEqual(200 + strlen('The mail server did not accept the message: '), strlen($r['message']));
        $row = $this->db->one('SELECT status, detail FROM messages WHERE public_id = ?', [$pid]);
        $this->assertSame('failed', $row['status']);
        $this->assertLessThanOrEqual(300, strlen($row['detail']));
        $this->assertStringContainsString('sendmail exited 75', $row['detail']);
        // And the operator can try again once the mail server is back.
        $this->assertTrue($this->retryer()->retry($pid)['ok']);
    }

    public function test_a_write_that_fails_midway_rolls_the_status_back_and_sends_nothing(): void
    {
        $pid = $this->stored();
        $this->db->query("CREATE TRIGGER no_events BEFORE INSERT ON message_events BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        try {
            $this->retryer()->retry($pid);
            $this->fail('The database error must reach the caller.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('disk full', $e->getMessage());
        }
        $this->assertSame('failed', $this->statusOf($pid), 'the claim on the message was undone');
        $this->assertSame([], glob($this->spool . '/*.eml'));
        $this->assertSame(0, $this->db->transactionDepth(), 'no transaction is left open');
    }


    /** @return array<string, array{string}> */
    public static function awkwardErrors(): array
    {
        return ['cut lands inside a character' => ['x' . str_repeat('é', 400)], 'bytes that are not UTF-8' => ["bo\xEEte pleine"]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('awkwardErrors')]
    public function test_the_reason_for_a_failed_hand_off_is_always_readable_text(string $error): void
    {
        $pid = $this->stored();
        $r = $this->retryer($this->failingSendmail($error))->retry($pid);
        $this->assertTrue(mb_check_encoding($r['message'], 'UTF-8'));
        $this->assertTrue(mb_check_encoding($this->db->one('SELECT detail FROM messages WHERE public_id = ?', [$pid])['detail'], 'UTF-8'));
    }
}
