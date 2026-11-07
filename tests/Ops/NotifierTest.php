<?php // tests/Ops/NotifierTest.php
namespace App\Tests\Ops;
use App\Mail\Sendmail;

final class NotifierTest extends OpsTestCase
{
    public function test_both_channels_fire(): void
    {
        $r = $this->notifier->send('Disk is full', "Free some space.");
        $this->assertTrue($r['email']);
        $this->assertTrue($r['webhook']);
        $this->assertCount(1, $this->emails());
        $this->assertStringContainsString('Subject: [Kipsend] Disk is full', $this->emails()[0]);
        $this->assertStringContainsString('To: owner@example.net', $this->emails()[0]);
        $this->assertSame('https://ntfy.example.net/kipsend', $this->posts[0]['url']);
        $this->assertStringContainsString('Free some space.', $this->posts[0]['body']);
    }

    public function test_the_webhook_uses_a_five_second_timeout(): void
    {
        $this->notifier->send('t', 'b');
        $this->assertSame(5, $this->posts[0]['timeout']);
    }

    public function test_a_failing_webhook_does_not_block_the_email(): void
    {
        $this->webhookFails = true;
        $r = $this->notifier->send('t', 'b');
        $this->assertTrue($r['email']);
        $this->assertFalse($r['webhook']);
        $this->assertCount(1, $this->emails());
        $this->assertNotSame([], $r['errors']);
    }

    public function test_a_failing_email_does_not_block_the_webhook(): void
    {
        $n = $this->makeNotifier(new Sendmail('/nonexistent/sendmail'));
        $r = $n->send('t', 'b');
        $this->assertFalse($r['email']);
        $this->assertTrue($r['webhook']);
        $this->assertCount(1, $this->posts);
    }

    public function test_a_server_error_status_counts_as_a_failed_webhook(): void
    {
        $n = new \App\Ops\Notifier(new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'), '', '', 'https://x.example.net/h', fn() => 503, fn() => $this->now);
        $r = $n->send('t', 'b');
        $this->assertNull($r['email']);
        $this->assertFalse($r['webhook']);
        $this->assertFalse($n->delivered($r));
    }

    public function test_unconfigured_channels_are_skipped(): void
    {
        $n = $this->makeNotifier(new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'), '', '');
        $r = $n->send('t', 'b');
        $this->assertNull($r['email']);
        $this->assertNull($r['webhook']);
        $this->assertSame([], $this->posts);
    }

    private function guarded(string $url, bool $internal = false, array $dns = []): \App\Ops\Notifier
    {
        $guard = new \App\Webhooks\UrlGuard(null, fn(string $h): array => $dns[$h] ?? [], $internal);
        return new \App\Ops\Notifier(new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'), '', '', $url,
            function (string $url, string $body, array $headers, int $timeout, ?string $ip = null): int { $this->posts[] = compact('url', 'ip'); return 200; }, fn() => $this->now, $guard);
    }

    public function test_the_alert_post_refuses_private_addresses_and_never_sends(): void
    {
        foreach (['https://169.254.169.254/latest', 'https://127.0.0.1/x', 'https://push.example.net/x', 'http://push.example.net/x'] as $url) {
            $r = $this->guarded($url, false, ['push.example.net' => ['10.0.0.5']])->send('t', 'b');
            $this->assertFalse($r['webhook'], $url);
            $this->assertStringContainsString('blocked', $r['errors'][0]);
        }
        $this->assertSame([], $this->posts);
    }

    public function test_the_alert_post_connects_to_the_address_the_guard_approved(): void
    {
        $r = $this->guarded('https://push.example.net/x', false, ['push.example.net' => ['93.184.216.34']])->send('t', 'b');
        $this->assertTrue($r['webhook']);
        $this->assertSame('93.184.216.34', $this->posts[0]['ip']);
    }

    public function test_the_operator_flag_allows_an_internal_push_service_over_http(): void
    {
        $r = $this->guarded('http://ntfy.lan.example/alerts', true, ['ntfy.lan.example' => ['10.0.0.5']])->send('t', 'b');
        $this->assertTrue($r['webhook']);
        $this->assertSame('10.0.0.5', $this->posts[0]['ip']);
        $this->assertTrue($this->guarded('http://127.0.0.1:9000/x', true)->send('t', 'b')['webhook']);
    }

    public function test_services_guard_the_alert_url_by_default_and_the_env_flag_opens_it(): void
    {
        $cfg = fn(array $extra = []) => ['kipsend' => $extra + ['sendmail' => dirname(__DIR__, 2) . '/bin/fake-sendmail', 'alert_email' => '', 'alert_from' => '', 'alert_webhook_url' => 'http://127.0.0.1:9/x']];
        $r = (new \App\Ops\Services($this->db, $cfg()))->notifier()->send('t', 'b');
        $this->assertStringContainsString('blocked', $r['errors'][0]);
        // Opened: the guard lets it through, so the failure is now the refused connection to the closed local port.
        $r = (new \App\Ops\Services($this->db, $cfg(['alert_allow_internal' => true])))->notifier()->send('t', 'b');
        $this->assertStringNotContainsString('blocked', implode(' ', $r['errors']));
        putenv('KIPSEND_ALERT_ALLOW_INTERNAL=0');
        try {
            $r = (new \App\Ops\Services($this->db, $cfg()))->notifier()->send('t', 'b');
            $this->assertStringContainsString('blocked', $r['errors'][0], '"0" must not turn the flag on');
        } finally {
            putenv('KIPSEND_ALERT_ALLOW_INTERNAL');
        }
    }
}
