<?php // tests/Ops/SendGuardsTest.php
namespace App\Tests\Ops;
use App\Mail\{ApiKeys, RecipientDomains, Sendmail};
use App\Ops\{CircuitBreaker, WarmUp};
use Kip\Testing\TestClient;

/** The send path refuses mail when the breaker has paused it or the warm-up cap is used up. */
final class SendGuardsTest extends OpsTestCase
{
    private TestClient $client;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->container->instance(Sendmail::class, new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'));
        $this->app->container->instance(RecipientDomains::class, new RecipientDomains($this->db, fn(string $d, string $t): ?array => $t === 'MX' ? ['mx.' . $d] : []));
        $this->key = (new ApiKeys($this->db))->create('test', null, 10000);
        $this->client = new TestClient($this->app);
        (new WarmUp($this->db))->off(); // each test turns on what it needs
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function send(string $to = 'a@dest.test'): array
    {
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => $to, 'subject' => 'Hello', 'text' => 'Hi'], ['authorization' => 'Bearer ' . $this->key]);
        return [$res->status, json_decode($res->body, true)];
    }

    public function test_a_paused_domain_is_refused_with_503_and_the_reason_then_resumes(): void
    {
        $this->assertSame(202, $this->send()[0]);
        $this->traffic(100, 9);
        $breaker = new CircuitBreaker($this->db, $this->alerts, [], fn() => time());
        $breaker->evaluate();
        [$status, $body] = $this->send('b@dest.test');
        $this->assertSame(503, $status);
        $this->assertSame('sending_paused', $body['error']['code']);
        $this->assertStringContainsString('Bounce rate', $body['error']['message']);
        $breaker->resume('domain', 'example.com');
        $this->assertSame(202, $this->send('c@dest.test')[0]);
    }

    public function test_a_paused_key_is_refused_with_503(): void
    {
        $this->db->query("UPDATE api_keys SET paused_at = '2026-11-07 00:00:00', paused_reason = 'Too many bounces.'");
        [$status, $body] = $this->send();
        $this->assertSame(503, $status);
        $this->assertSame('sending_paused', $body['error']['code']);
        $this->assertStringContainsString('Too many bounces.', $body['error']['message']);
    }

    public function test_a_paused_key_answers_503_with_a_retry_after_header(): void
    {
        $this->db->query("UPDATE api_keys SET paused_at = '2026-11-07 00:00:00', paused_reason = 'Too many bounces.'");
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'Hello', 'text' => 'Hi'], ['authorization' => 'Bearer ' . $this->key]);
        $this->assertSame(503, $res->status);
        $this->assertSame('900', $res->headers['Retry-After'] ?? null);
    }

    public function test_a_paused_domain_answers_503_with_a_retry_after_header(): void
    {
        $this->db->query("UPDATE domains SET paused_at = '2026-11-07 00:00:00', paused_reason = 'bounce rate'");
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'Hello', 'text' => 'Hi'], ['authorization' => 'Bearer ' . $this->key]);
        $this->assertSame(503, $res->status);
        $this->assertSame('900', $res->headers['Retry-After'] ?? null);
    }

    public function test_the_warmup_cap_returns_429_when_the_days_count_would_pass_it(): void
    {
        (new WarmUp($this->db))->set(2);
        $this->assertSame(202, $this->send('a@dest.test')[0]);
        $this->assertSame(202, $this->send('b@dest.test')[0]);
        [$status, $body] = $this->send('c@dest.test');
        $this->assertSame(429, $status);
        $this->assertSame('warmup_limit', $body['error']['code']);
    }

    public function test_the_warmup_cap_is_rechecked_under_the_write_lock(): void
    {
        (new WarmUp($this->db))->set(2);
        $seen = 0;
        // A competing request uses up the day's cap after our early check but before we hold the lock.
        $this->db->onQuery(function (string $sql) use (&$seen): void {
            if ($sql === 'DELETE FROM settings WHERE 0' && ++$seen === 1) {
                $this->msg(gmdate('Y-m-d H:i:s'), 'queued');
                $this->msg(gmdate('Y-m-d H:i:s'), 'queued', null, 1, 'b@dest.test');
            }
        });
        [$status, $body] = $this->send('c@dest.test');
        $this->assertSame(429, $status);
        $this->assertSame('warmup_limit', $body['error']['code']);
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) AS n FROM messages WHERE public_id LIKE 'msg_%' AND to_email = 'c@dest.test'")['n']);
    }

    public function test_suppressed_and_failed_rows_do_not_use_up_the_cap(): void
    {
        (new WarmUp($this->db))->set(2);
        $today = gmdate('Y-m-d H:i:s');
        $this->msg($today, 'suppressed');
        $this->msg($today, 'failed');
        $this->assertSame(202, $this->send('a@dest.test')[0]);
    }

    public function test_a_fresh_install_starts_at_the_default_cap_and_off_removes_it(): void
    {
        $today = gmdate('Y-m-d H:i:s');
        $this->db->query("DELETE FROM settings WHERE \"key\" = 'warmup_cap'");
        for ($i = 0; $i < 50; $i++) $this->msg($today, 'delivered', null, 1, "u$i@dest.test");
        $this->assertSame(429, $this->send()[0]);
        (new WarmUp($this->db))->off();
        $r = $this->send();
        $this->assertSame(202, $r[0], json_encode($r[1]));
    }
}
