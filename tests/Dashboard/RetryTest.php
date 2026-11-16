<?php // tests/Dashboard/RetryTest.php
namespace App\Tests\Dashboard;
use App\Mail\Sendmail;

final class RetryTest extends DashboardTestCase
{
    private string $spool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spool = $this->tmp . '/spool';
        $this->app->container->instance(Sendmail::class, new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'));
    }

    private function failed(string $pid = 'pub-r', string $status = 'failed', string $to = 'ann@dest.test'): int
    {
        $id = $this->seedMessage($pid, $to, $status, gmdate('Y-m-d H:i:s'));
        $this->db->query('UPDATE messages SET raw_message = ? WHERE id = ?', ["From: hi@example.com\r\nTo: $to\r\nSubject: Hello\r\n\r\nBody\r\n", $id]);
        return $id;
    }

    /** In acs mode the screen says so instead of offering a button that would send unsigned mail. */
    public function test_acs_mode_shows_the_blocker_and_refuses_the_endpoint(): void
    {
        $this->app->container->instance(\App\Provider\ProviderConfig::class,
            new \App\Provider\ProviderConfig('acs', null, null, 'kipsend', 'https://kip.communication.azure.com', 'a2V5', 'topsecret'));
        $id = $this->failed();
        $page = $this->ok($this->admin->get('/messages/show/pub-r'));
        $this->assertStringContainsString('Not retryable: This install sends through Azure Communication Services', $page);
        $this->assertStringNotContainsString('Retry Sending', $page);
        $this->admin->postWithToken('/messages/retry/pub-r');
        $this->assertSame('failed', $this->db->one('SELECT status FROM messages WHERE id = ?', [$id])['status']);
        $this->assertSame([], glob($this->spool . '/*.eml'), 'nothing reached any transport');
    }

    private function retry(string $pid = 'pub-r'): string
    {
        $this->admin->postWithToken("/messages/retry/$pid");
        return $this->ok($this->admin->get("/messages/show/$pid"));
    }

    public function test_a_failed_message_is_handed_back_to_sendmail_with_a_new_queued_event(): void
    {
        $id = $this->failed();
        $this->assertStringContainsString('Retry Sending', $this->ok($this->admin->get('/messages/show/pub-r')));
        $body = $this->retry();
        $this->assertStringContainsString('handed back to the mail server', $body);
        $this->assertSame('queued', $this->db->one('SELECT status FROM messages WHERE id = ?', [$id])['status']);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) n FROM message_events WHERE message_id = ? AND kind = 'queued'", [$id])['n']);
        $files = glob($this->spool . '/*.eml');
        $this->assertCount(1, $files);
        $eml = (string) file_get_contents($files[0]);
        $this->assertStringContainsString('-f bounce+pub-r@bounces.example.com -- ann@dest.test', $eml, 'same recipient, bounce address that finds this message again');
        $this->assertStringContainsString("Subject: Hello\r\n\r\nBody", $eml);
    }

    public function test_expired_and_policy_bounced_messages_can_be_retried(): void
    {
        $this->failed('pub-e', 'expired');
        $this->assertStringContainsString('handed back', $this->retry('pub-e'));
        $id = $this->failed('pub-b', 'bounced');
        $this->seedEvent($id, 'bounced', '554 5.7.1 blocked by policy', 'hard');
        $this->db->query('UPDATE message_events SET reputation = 1 WHERE message_id = ?', [$id]);
        $this->assertStringContainsString('handed back', $this->retry('pub-b'));
    }

    public function test_a_hard_bounce_to_a_dead_address_is_not_retryable(): void
    {
        $id = $this->failed('pub-h', 'bounced');
        $this->seedEvent($id, 'bounced', '550 5.1.1 user unknown', 'hard');
        $page = $this->ok($this->admin->get('/messages/show/pub-h'));
        $this->assertStringNotContainsString('Retry Sending', $page);
        $this->assertStringContainsString('Not retryable', $page);
        $this->assertStringContainsString('rejected the address', $this->retry('pub-h'));
        $this->assertSame([], glob($this->spool . '/*.eml'));
    }

    public function test_delivered_and_suppressed_messages_have_no_retry(): void
    {
        $this->failed('pub-d', 'delivered');
        $this->assertStringNotContainsString('Retry Sending', $this->ok($this->admin->get('/messages/show/pub-d')));
        $this->assertStringContainsString('Only failed', $this->retry('pub-d'));
        $this->failed('pub-s', 'suppressed');
        $this->assertStringContainsString('Only failed', $this->retry('pub-s'));
    }

    public function test_a_suppressed_recipient_is_refused_even_after_the_failure(): void
    {
        $this->failed();
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('ann@dest.test','hard_bounce','t','2026-11-01 00:00:00')");
        $this->assertStringContainsString('suppression list', $this->retry());
        $this->assertSame('failed', $this->db->one("SELECT status FROM messages WHERE public_id = 'pub-r'")['status']);
        $this->assertSame([], glob($this->spool . '/*.eml'));
    }

    public function test_a_paused_domain_or_key_is_refused(): void
    {
        $this->failed();
        $this->db->query("UPDATE domains SET paused_at = '2026-11-07 00:00:00', paused_reason = 'x' WHERE id = 1");
        $this->assertStringContainsString('domain is paused', $this->retry());
        $this->db->query('UPDATE domains SET paused_at = NULL WHERE id = 1');
        $k = $this->key('kk');
        $this->db->query("UPDATE messages SET api_key_id = (SELECT id FROM api_keys LIMIT 1)");
        $this->db->query("UPDATE api_keys SET paused_at = '2026-11-07 00:00:00'");
        $this->assertStringContainsString('API key', $this->retry());
        $this->assertNotSame('', $k);
        $this->assertSame([], glob($this->spool . '/*.eml'));
    }

    public function test_the_warm_up_cap_is_respected(): void
    {
        $this->failed();
        $this->db->query("INSERT INTO settings (\"key\", value, updated_at) VALUES ('warmup_cap', '1', '2026-11-07 00:00:00')");
        $this->seedMessage('pub-x', 'x@dest.test', 'delivered', gmdate('Y-m-d H:i:s'));
        $this->assertStringContainsString('warm-up limit', $this->retry());
    }

    public function test_a_competing_retry_that_wins_the_write_lock_makes_this_one_refuse(): void
    {
        $id = $this->failed();
        // Another retry queues the message after our guards passed but before we hold the write lock.
        $seen = 0;
        $this->db->onQuery(function (string $sql) use (&$seen, $id): void {
            if ($sql === 'DELETE FROM settings WHERE 0' && ++$seen === 1) {
                $this->db->query("UPDATE messages SET status = 'queued' WHERE id = ?", [$id]);
            }
        });
        $this->assertStringContainsString('no longer', $this->retry());
        $this->assertSame([], glob($this->spool . '/*.eml'), 'nothing is handed to the mail server twice');
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) n FROM message_events WHERE message_id = ? AND kind = 'queued'", [$id])['n']);
    }

    public function test_the_warm_up_cap_is_rechecked_under_the_write_lock(): void
    {
        $this->failed();
        $this->db->query("INSERT INTO settings (\"key\", value, updated_at) VALUES ('warmup_cap', '1', '2026-11-07 00:00:00')");
        $seen = 0;
        $this->db->onQuery(function (string $sql) use (&$seen): void {
            if ($sql === 'DELETE FROM settings WHERE 0' && ++$seen === 1) $this->seedMessage('pub-race', 'x@dest.test', 'delivered', gmdate('Y-m-d H:i:s'));
        });
        $this->assertStringContainsString('warm-up limit', $this->retry());
        $this->assertSame('failed', $this->db->one("SELECT status FROM messages WHERE public_id = 'pub-r'")['status']);
        $this->assertSame([], glob($this->spool . '/*.eml'));
    }

    public function test_a_message_whose_stored_copy_is_gone_says_so(): void
    {
        $id = $this->failed();
        $this->db->query('UPDATE messages SET raw_message = NULL WHERE id = ?', [$id]);
        $this->assertStringContainsString('stored copy', $this->ok($this->admin->get('/messages/show/pub-r')));
        $this->assertStringNotContainsString('Retry Sending', $this->ok($this->admin->get('/messages/show/pub-r')));
    }

    public function test_a_sendmail_failure_marks_the_message_failed_and_tells_the_operator(): void
    {
        $this->failed();
        $this->app->container->instance(Sendmail::class, new Sendmail('/bin/false'));
        $this->assertStringContainsString('did not accept', $this->retry());
        $this->assertSame('failed', $this->db->one("SELECT status FROM messages WHERE public_id = 'pub-r'")['status']);
    }

    public function test_an_unknown_message_and_a_missing_token_do_nothing(): void
    {
        $this->assertSame(302, $this->admin->postWithToken('/messages/retry/nope')->status);
        $this->assertSame(403, $this->admin->post('/messages/retry/pub-r')->status);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM message_events')['n']);
    }
}
