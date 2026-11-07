<?php // tests/Ops/NotifierEdgeCasesTest.php
namespace App\Tests\Ops;
use App\Mail\Sendmail;
use App\Ops\Notifier;
use App\Tests\Support\LoopbackServer;
use App\Webhooks\UrlGuard;

/** Alert delivery: status boundaries, header safety, one channel failing, and the real POST path on loopback. */
final class NotifierEdgeCasesTest extends OpsTestCase
{
    private function fake(): Sendmail { return new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'); }

    /** @return array<string,mixed> */
    private function last(): array { return $this->posts[array_key_last($this->posts)]; }

    public function test_http_status_boundaries_199_and_300_fail_200_and_299_pass(): void
    {
        foreach ([199 => false, 200 => true, 204 => true, 299 => true, 300 => false, 301 => false, 404 => false, 500 => false, 0 => false] as $status => $ok) {
            $n = new Notifier($this->fake(), '', '', 'https://ntfy.example.net/x', fn () => $status, fn () => $this->now);
            $r = $n->send('s', 'b');
            $this->assertSame($ok, $r['webhook'], (string) $status);
            $this->assertSame($ok ? [] : ["webhook: HTTP $status"], $r['errors']);
        }
    }

    public function test_the_title_header_stays_on_one_ascii_line_whatever_the_subject(): void
    {
        $this->makeNotifier($this->fake())->send("Zoë\r\nX-Injected: yes\t日本 \x7f end", 'b');
        $title = $this->last()['headers']['Title'];
        $this->assertMatchesRegularExpression('/^[\x20-\x7e]+$/', $title);
        $this->assertStringStartsWith('[Kipsend] Zo', $title);
        $this->assertSame(1, preg_match_all('/X-Injected/', $title));
        $this->assertStringNotContainsString("\n", $title);
        $this->assertSame('text/plain; charset=utf-8', $this->last()['headers']['Content-Type']);
    }

    public function test_the_body_is_posted_unchanged_including_unicode_and_newlines(): void
    {
        $body = "line one\nZoë 日本\n\nline four ";
        $this->makeNotifier($this->fake())->send('s', $body);
        $this->assertSame($body, $this->last()['body']);
    }

    public function test_the_email_needs_both_an_address_and_a_from(): void
    {
        foreach ([['', 'alerts@mail.example.com'], ['owner@example.net', '']] as [$to, $from]) {
            $n = new Notifier($this->fake(), $to, $from, '', null, fn () => $this->now);
            $this->assertSame(['email' => null, 'webhook' => null, 'errors' => []], $n->send('s', 'b'));
        }
        $this->assertSame([], $this->emails());
    }

    public function test_the_email_carries_a_prefixed_subject_unicode_body_and_the_envelope_sender(): void
    {
        $this->makeNotifier($this->fake())->email('Gmail reputation LOW', "Zoë says 日本");
        $raw = file_get_contents(glob($this->spool . '/*.eml')[0]);
        $this->assertStringContainsString('X-Envelope: -i -f alerts@mail.example.com -- owner@example.net', $raw);
        $mail = $this->emails()[0];
        $this->assertStringContainsString('[Kipsend] Gmail reputation LOW', $mail);
        $this->assertStringContainsString('Zoë says 日本', $mail);
    }

    public function test_every_alert_email_gets_its_own_message_id_on_the_sender_domain(): void
    {
        $n = $this->makeNotifier($this->fake());
        $n->email('a', 'b');
        $n->email('a', 'b');
        $ids = [];
        foreach (glob($this->spool . '/*.eml') as $f) {
            preg_match('/^Message-ID: <?(alert-[0-9a-f]{16}@mail\.example\.com)>?/mi', (string) file_get_contents($f), $m);
            $ids[] = $m[1] ?? null;
        }
        $this->assertCount(2, array_unique($ids));
        $this->assertNotContains(null, $ids);
    }

    public function test_a_sendmail_failure_is_recorded_with_its_message_and_the_webhook_still_goes(): void
    {
        $bad = $this->makeNotifier(new Sendmail('/bin/sh'));
        $r = $bad->send('s', 'b');
        $this->assertFalse($r['email']);
        $this->assertTrue($r['webhook']);
        $this->assertStringStartsWith('email: ', $r['errors'][0]);
        $this->assertTrue(Notifier::delivered($r));
    }

    public function test_both_channels_failing_is_not_delivered_and_lists_both_errors_in_order(): void
    {
        $this->webhookFails = true;
        $r = $this->makeNotifier(new Sendmail('/nonexistent/sendmail'))->send('s', 'b');
        $this->assertFalse(Notifier::delivered($r));
        $this->assertCount(2, $r['errors']);
        $this->assertStringStartsWith('email: ', $r['errors'][0]);
        $this->assertSame('webhook: connection refused', $r['errors'][1]);
    }

    public function test_delivered_is_true_only_for_a_real_true(): void
    {
        $this->assertFalse(Notifier::delivered(['email' => null, 'webhook' => null, 'errors' => []]));
        $this->assertFalse(Notifier::delivered(['email' => false, 'webhook' => null, 'errors' => []]));
        $this->assertTrue(Notifier::delivered(['email' => null, 'webhook' => true, 'errors' => []]));
        $this->assertTrue(Notifier::delivered(['email' => true, 'webhook' => false, 'errors' => []]));
    }

    public function test_a_blocked_url_is_reported_as_blocked_without_calling_the_poster(): void
    {
        $guard = new UrlGuard(null, fn () => ['10.0.0.1']);
        $n = new Notifier($this->fake(), '', '', 'https://push.example.net/x', function () { $this->fail('must not post'); }, fn () => $this->now, $guard);
        $r = $n->send('s', 'b');
        $this->assertFalse($r['webhook']);
        $this->assertStringStartsWith('webhook: blocked, ', $r['errors'][0]);
    }

    public function test_the_email_channel_alone_never_touches_the_webhook(): void
    {
        $r = $this->makeNotifier($this->fake())->email('s', 'b');
        $this->assertTrue($r['email']);
        $this->assertNull($r['webhook']);
        $this->assertSame([], $this->posts);
    }

    public function test_the_real_post_path_sends_text_and_reads_the_status_over_loopback(): void
    {
        $srv = new LoopbackServer();
        try {
            $guard = new UrlGuard(null, null, true);
            $mk = fn (string $path) => new Notifier($this->fake(), '', '', $srv->url($path), null, fn () => $this->now, $guard);
            $this->assertTrue($mk('/echo')->send('s', 'Zoë 日本')['webhook']);
            $this->assertSame(['email' => null, 'webhook' => false, 'errors' => ['webhook: HTTP 503']], $mk('/status/503')->send('s', 'b'));
            $this->assertSame('webhook: HTTP 302', $mk('/redirect')->send('s', 'b')['errors'][0], 'a redirect is a failure, never followed');
        } finally {
            $srv->stop();
        }
    }

    public function test_the_real_post_path_turns_a_dead_endpoint_into_an_error_not_an_exception(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1];
        fclose($sock);
        $n = new Notifier($this->fake(), '', '', "http://127.0.0.1:$port/x", null, fn () => $this->now, new UrlGuard(null, null, true));
        $r = $n->send('s', 'b');
        $this->assertFalse($r['webhook']);
        $this->assertStringStartsWith('webhook: ', $r['errors'][0]);
    }
}
