<?php // tests/SendTest.php
namespace App\Tests;
use App\Mail\{ApiKeys, Sendmail, Suppressions};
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
        $this->db->query("INSERT INTO domains (name, bounce_domain, created_at) VALUES ('example.com','bounces.example.com','2026-01-01 00:00:00')");
        $this->key = (new ApiKeys($this->db))->create('test', null, 5);
        $this->suppress = new Suppressions($this->db);
        $this->client = new TestClient($app);
    }
    private Suppressions $suppress;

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
}
