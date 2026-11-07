<?php // tests/SendTest.php
namespace App\Tests;
use App\Mail\{ApiKeys, RecipientDomains, Sendmail, Suppressions};
use Kip\{App, Database, Migrations\Migrator};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class SendTest extends TestCase
{
    private TestClient $client;
    private Database $db;
    private string $spool;
    private string $key;

    protected function setUp(): void
    {
        $this->spool = sys_get_temp_dir() . '/kipsend-spool-' . bin2hex(random_bytes(4));
        mkdir($this->spool);
        putenv('KIPSEND_SPOOL=' . $this->spool);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__) . '/app/views']);
        $this->db = $app->container->make(Database::class);
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.php') as $f) {
            (require $f)->up($this->db);
        }
        $app->container->instance(Sendmail::class, new Sendmail(dirname(__DIR__) . '/bin/fake-sendmail'));
        // No test touches the network: every domain has an MX unless a test says otherwise.
        $app->container->instance(RecipientDomains::class, new RecipientDomains($this->db, function (string $domain, string $type): ?array {
            return array_key_exists($domain, $this->dns) ? ($this->dns[$domain][$type] ?? []) : ($type === 'MX' ? ['mx.' . $domain] : []);
        }));
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->key = (new ApiKeys($this->db))->create('test', null, 5);
        $this->suppress = new Suppressions($this->db);
        $this->client = new TestClient($app);
    }
    private Suppressions $suppress;
    /** @var array<string, array<string, list<string>|null>> per-domain record overrides: domain => type => answer */
    private array $dns = [];

    protected function tearDown(): void
    {
        foreach (glob($this->spool . '/*') ?: [] as $f) unlink($f);
        rmdir($this->spool);
    }

    /** @return array<string,string> */
    private function auth(?string $key = null): array { return ['authorization' => 'Bearer ' . ($key ?? $this->key)]; }

    /** @return list<string> */
    private function spooled(): array { return glob($this->spool . '/*.eml') ?: []; }

    public function test_send_queues_a_message_with_a_verp_envelope(): void
    {
        $res = $this->client->postJson('/v1/send', [
            'from' => 'Hogwarts <hi@example.com>', 'to' => 'a@dest.test', 'subject' => 'Hello', 'text' => 'Hi there', 'html' => '<p>Hi there</p>',
        ], $this->auth());
        $this->assertSame(202, $res->status);
        $out = json_decode($res->body, true);
        $this->assertSame('queued', $out['messages'][0]['status']);
        $pid = $out['messages'][0]['id'];
        $files = $this->spooled();
        $this->assertCount(1, $files);
        $raw = file_get_contents($files[0]);
        $this->assertStringContainsString("bounce+$pid@bounces.example.com", strtok($raw, "\n"));
        $this->assertStringContainsString('multipart/alternative', $raw);
        $this->assertStringContainsString("Message-ID: <$pid@example.com>", $raw);
        $this->assertStringContainsString('From: "Hogwarts" <hi@example.com>', $raw);
    }

    public function test_bad_or_missing_key_is_401(): void
    {
        $this->assertSame(401, $this->client->postJson('/v1/send', ['to' => 'a@b.test'])->status);
        $this->assertSame(401, $this->client->postJson('/v1/send', ['to' => 'a@b.test'], $this->auth('ks_' . str_repeat('0', 40)))->status);
        $this->assertSame([], $this->spooled());
    }

    public function test_unknown_domain_is_422(): void
    {
        $res = $this->client->postJson('/v1/send', ['from' => 'x@nope.test', 'to' => 'a@b.test', 'subject' => 's', 'text' => 't'], $this->auth());
        $this->assertSame(422, $res->status);
        $this->assertSame('unknown_domain', json_decode($res->body, true)['error']['code']);
    }

    public function test_suppressed_recipient_is_skipped_and_never_handed_to_postfix(): void
    {
        $this->suppress->add('Bad@Dest.test', 'hard_bounce', 'test');
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => ['bad@dest.test', 'ok@dest.test'], 'subject' => 's', 'text' => 't'], $this->auth());
        $this->assertSame(202, $res->status);
        $m = json_decode($res->body, true)['messages'];
        $this->assertSame(['suppressed', 'queued'], array_column($m, 'status'));
        $this->assertCount(1, $this->spooled());
    }

    public function test_all_recipients_suppressed_is_422(): void
    {
        $this->suppress->add('bad@dest.test', 'hard_bounce', 'test');
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'bad@dest.test', 'subject' => 's', 'text' => 't'], $this->auth());
        $this->assertSame(422, $res->status);
        $this->assertSame('recipient_suppressed', json_decode($res->body, true)['error']['code']);
    }

    public function test_daily_limit_returns_429(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(202, $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => "u$i@dest.test", 'subject' => 's', 'text' => 't'], $this->auth())->status);
        }
        $this->assertSame(429, $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'u9@dest.test', 'subject' => 's', 'text' => 't'], $this->auth())->status);
    }

    public function test_header_injection_is_refused(): void
    {
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => "Hi\r\nBcc: x@evil.test", 'text' => 't'], $this->auth());
        $this->assertSame(422, $res->status);
        $this->assertSame([], $this->spooled());
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 's', 'text' => 't', 'headers' => ['Bcc' => 'x@evil.test']], $this->auth());
        $this->assertSame(422, $res->status);
    }

    public function test_non_ascii_subject_is_encoded_and_message_is_readable_back(): void
    {
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'Café ☕', 'text' => 'ünï'], $this->auth());
        $pid = json_decode($res->body, true)['messages'][0]['id'];
        $raw = file_get_contents($this->spooled()[0]);
        $this->assertStringContainsString('Subject: =?UTF-8?B?', $raw);
        $get = $this->client->get('/v1/messages/' . $pid, [], $this->auth());
        $this->assertSame(200, $get->status);
        $this->assertSame('queued', json_decode($get->body, true)['status']);
    }

    /** @return array<string,mixed> */
    private function send(array $over = [], ?string $key = null): \Kip\Http\Response
    {
        return $this->client->postJson('/v1/send', $over + ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 's', 'text' => 't'], $this->auth($key));
    }

    private function errorCode(\Kip\Http\Response $r): string { return json_decode($r->body, true)['error']['code']; }

    public function test_pending_domain_is_refused_until_activated(): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, created_at) VALUES ('new.test','bounces.new.test','2026-01-01 00:00:00')");
        $this->assertSame('pending', $this->db->one("SELECT status FROM domains WHERE name = 'new.test'")['status']);
        $res = $this->send(['from' => 'hi@new.test']);
        $this->assertSame(422, $res->status);
        $this->assertSame('domain_not_verified', $this->errorCode($res));
        $this->assertSame([], $this->spooled());
        $this->db->query("UPDATE domains SET status = 'active' WHERE name = 'new.test'");
        $this->assertSame(202, $this->send(['from' => 'hi@new.test'])->status);
    }

    public function test_sixth_message_to_one_address_in_an_hour_is_429_across_keys(): void
    {
        $other = (new ApiKeys($this->db))->create('other', null, 100);
        $big = (new ApiKeys($this->db))->create('big', null, 100);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(202, $this->send([], $i % 2 === 0 ? $big : $other)->status);
        }
        $res = $this->send([], $big);
        $this->assertSame(429, $res->status);
        $this->assertSame('recipient_rate', $this->errorCode($res));
        $this->assertCount(5, $this->spooled());
        $this->assertSame(202, $this->send(['to' => 'else@dest.test'], $big)->status);
    }

    public function test_recipient_cap_ignores_old_and_suppressed_rows_and_counts_a_repeated_address_once(): void
    {
        $big = (new ApiKeys($this->db))->create('big', null, 100);
        $old = gmdate('Y-m-d H:i:s', time() - 3700);
        for ($i = 0; $i < 5; $i++) {
            $this->db->query("INSERT INTO messages (public_id, domain_id, message_id, from_email, to_email, subject, status, created_at, updated_at) VALUES (?,1,?,'hi@example.com','a@dest.test','s','queued',?,?)", ["old$i", "old$i@x", $old, $old]);
        }
        // Five hour-old rows do not count, and a batch that lists the address twice counts it once.
        $this->assertSame(202, $this->send(['to' => ['a@dest.test', 'A@dest.test']], $big)->status);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM messages WHERE to_email = 'a@dest.test' AND created_at > '" . $old . "'")['n']);
    }

    public function test_recipient_cap_comes_from_the_constructor(): void
    {
        $svc = new \App\Mail\SendService($this->db, $this->suppress, new Sendmail(dirname(__DIR__) . '/bin/fake-sendmail'),
            new RecipientDomains($this->db, fn($d, $t) => $t === 'MX' ? ['mx'] : []), 1);
        $key = $this->db->one('SELECT * FROM api_keys LIMIT 1');
        $in = ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 's', 'text' => 't'];
        $svc->send($key, $in);
        $this->expectException(\App\Mail\ApiError::class);
        $svc->send($key, $in);
    }

    public function test_typo_domain_is_marked_failed_and_never_handed_to_postfix(): void
    {
        $this->dns['gmial.test'] = ['MX' => [], 'A' => [], 'AAAA' => []];
        $res = $this->send(['to' => ['x@gmial.test', 'ok@dest.test']]);
        $this->assertSame(202, $res->status);
        $m = json_decode($res->body, true)['messages'];
        $this->assertSame(['failed', 'queued'], array_column($m, 'status'));
        $this->assertSame('recipient_domain_invalid', $m[0]['reason']);
        $this->assertCount(1, $this->spooled());
        $row = $this->db->one("SELECT status, detail FROM messages WHERE to_email = 'x@gmial.test'");
        $this->assertSame(['failed', 'recipient_domain_invalid'], [$row['status'], $row['detail']]);
    }

    public function test_every_recipient_invalid_is_422(): void
    {
        $this->dns['gmial.test'] = ['MX' => [], 'A' => [], 'AAAA' => []];
        $res = $this->send(['to' => 'x@gmial.test']);
        $this->assertSame(422, $res->status);
        $this->assertSame('recipient_domain_invalid', $this->errorCode($res));
        $this->assertSame([], $this->spooled());
        $this->assertSame('failed', $this->db->one("SELECT status FROM messages WHERE to_email = 'x@gmial.test'")['status']);
    }

    public function test_every_message_carries_a_feedback_id_the_caller_cannot_set(): void
    {
        $this->assertSame(202, $this->send()->status);
        $raw = file_get_contents($this->spooled()[0]);
        $this->assertMatchesRegularExpression('/^Feedback-ID: \d+:example\.com:transactional:kipsend\r$/m', $raw);
        $res = $this->send(['headers' => ['Feedback-ID' => 'evil:x:y:z']]);
        $this->assertSame(422, $res->status);
        $this->assertSame('header_not_allowed', $this->errorCode($res));
    }

    public function test_feedback_id_fields_are_restricted_and_capped(): void
    {
        $id = \App\Mail\MessageBuilder::feedbackId(7, 'ex ample:com' . str_repeat('a', 80));
        [$k, $d, $c, $s] = explode(':', $id);
        $this->assertSame('7', $k);
        $this->assertSame(64, strlen($d));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $d);
        $this->assertSame(['transactional', 'kipsend'], [$c, $s]);
    }
}
