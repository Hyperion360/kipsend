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
}
