<?php // tests/Bounce/SuppressedSendTest.php
namespace App\Tests\Bounce;
use App\Mail\{ApiKeys, RecipientDomains, Sendmail};
use Kip\Testing\TestClient;

/** What the bounce rules produce must actually stop the send path. */
final class SuppressedSendTest extends BounceTestCase
{
    private TestClient $client;
    private string $spool;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spool = sys_get_temp_dir() . '/kipsend-spool-' . bin2hex(random_bytes(4));
        mkdir($this->spool);
        putenv('KIPSEND_SPOOL=' . $this->spool);
        $this->app->container->instance(Sendmail::class, new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'));
        // No network: every recipient domain has an MX.
        $this->app->container->instance(RecipientDomains::class, new RecipientDomains($this->db, fn(string $d, string $type): ?array => $type === 'MX' ? ['mx.' . $d] : []));
        $this->key = (new ApiKeys($this->db))->create('test', null, 50);
        $this->client = new TestClient($this->app);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool . '/*') ?: [] as $f) unlink($f);
        rmdir($this->spool);
        putenv('KIPSEND_SPOOL');
    }

    private function send(string $to): object
    {
        return $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => $to, 'subject' => 's', 'text' => 't'], ['authorization' => 'Bearer ' . $this->key]);
    }

    public function test_hard_bounce_then_send_is_refused_and_nothing_reaches_postfix(): void
    {
        $pid = $this->message(1, 'ghost@dest.test');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'ghost@dest.test', '5.1.1', 'bounced', 'no such user')]);
        $res = $this->send('ghost@dest.test');
        $this->assertSame(422, $res->status);
        $this->assertSame('recipient_suppressed', json_decode($res->body, true)['error']['code']);
        $this->assertSame([], glob($this->spool . '/*.eml') ?: []);
    }

    public function test_complaint_then_send_is_refused(): void
    {
        $pid = $this->message(1, 'grumpy@yahoo.test');
        $raw = str_replace(['{{PID}}', '{{TO}}', '{{RCPT}}'], [$pid, 'grumpy@yahoo.test', 'grumpy@yahoo.test'], file_get_contents(__DIR__ . '/../fixtures/arf-abuse.eml'));
        (new \App\Mail\Bounce\DsnIngest($this->db, $this->processor))->handle($raw, 'x@y.test');
        $this->assertSame(422, $this->send('grumpy@yahoo.test')->status);
    }

    public function test_mailbox_full_does_not_block_the_next_send(): void
    {
        $pid = $this->message(1, 'full@dest.test');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'full@dest.test', '5.2.2', 'bounced', 'Mailbox full')]);
        $this->assertSame(202, $this->send('full@dest.test')->status);
    }

    public function test_a_soft_suppression_blocks_until_a_delivery_lifts_it(): void
    {
        $this->suppress->addTemporary('slow@dest.test', 'soft_bounce', 'bounce');
        $this->assertSame(422, $this->send('slow@dest.test')->status);
        $pid = $this->message(1, 'slow@dest.test');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'slow@dest.test', '2.0.0', 'sent', 'ok')]);
        $this->assertSame(202, $this->send('slow@dest.test')->status);
    }
}
