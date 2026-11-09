<?php // tests/Controllers/V1IdempotencyTest.php
namespace App\Tests\Controllers;
use App\Mail\{ApiKeys, RecipientDomains, Sendmail};
use Kip\{App, Database};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class V1IdempotencyTest extends TestCase
{
    private TestClient $client;
    private Database $db;
    private string $spool;
    private string $key;
    private string $other;

    protected function setUp(): void
    {
        $this->spool = sys_get_temp_dir() . '/kipsend-idem-' . bin2hex(random_bytes(4));
        mkdir($this->spool);
        putenv('KIPSEND_SPOOL=' . $this->spool);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        $this->db = $app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $app->container->instance(Sendmail::class, new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'));
        $app->container->instance(RecipientDomains::class, new RecipientDomains($this->db, fn(string $d, string $t): ?array => $t === 'MX' ? ['mx.' . $d] : []));
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $keys = new ApiKeys($this->db);
        $this->key = $keys->create('a', null, 5);
        $this->other = $keys->create('b', null, 5);
        $this->client = new TestClient($app);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool . '/*') ?: [] as $f) unlink($f);
        rmdir($this->spool);
        putenv('KIPSEND_SPOOL');
    }

    /** @return array<string,string> */
    private function headers(?string $idem, ?string $key = null): array
    {
        return ['authorization' => 'Bearer ' . ($key ?? $this->key)] + ($idem !== null ? ['idempotency-key' => $idem] : []);
    }

    /** @return array<string,string> */
    private function mail(string $subject = 'Hello'): array
    {
        return ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => $subject, 'text' => 'Hi'];
    }

    private function rows(): int { return (int) $this->db->one('SELECT COUNT(*) AS n FROM messages')['n']; }
    private function spooled(): int { return count(glob($this->spool . '/*.eml') ?: []); }

    public function test_a_repeat_with_the_same_key_and_body_replays_and_sends_nothing(): void
    {
        $first = $this->client->postJson('/v1/send', $this->mail(), $this->headers('abc-1'));
        $this->assertSame(202, $first->status);
        $this->assertNull($first->headers['Idempotent-Replayed'] ?? null);
        $second = $this->client->postJson('/v1/send', $this->mail(), $this->headers('abc-1'));
        $this->assertSame(202, $second->status);
        $this->assertSame($first->body, $second->body);
        $this->assertSame('true', $second->headers['Idempotent-Replayed'] ?? null);
        $this->assertSame(1, $this->rows());
        $this->assertSame(1, $this->spooled());
    }

    public function test_the_same_key_with_a_different_body_is_422(): void
    {
        $this->client->postJson('/v1/send', $this->mail('One'), $this->headers('abc-1'));
        $res = $this->client->postJson('/v1/send', $this->mail('Two'), $this->headers('abc-1'));
        $this->assertSame(422, $res->status);
        $this->assertSame('idempotency_key_reused', json_decode($res->body, true)['error']['code']);
        $this->assertSame(1, $this->rows());
    }

    public function test_a_refused_request_releases_the_key_so_a_fixed_retry_sends(): void
    {
        $bad = $this->client->postJson('/v1/send', ['from' => 'nope'] + $this->mail(), $this->headers('abc-2'));
        $this->assertSame(422, $bad->status);
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) AS n FROM idempotency_keys WHERE idem_key = 'abc-2'")['n']);
        $fixed = $this->client->postJson('/v1/send', $this->mail(), $this->headers('abc-2'));
        $this->assertSame(202, $fixed->status);
        $this->assertSame(1, $this->rows());
    }

    public function test_a_repeat_while_the_first_is_running_is_409_with_retry_after(): void
    {
        $body = json_encode($this->mail(), JSON_UNESCAPED_SLASHES);
        $this->db->query('INSERT INTO idempotency_keys (api_key_id, idem_key, request_hash, created_at) VALUES (?,?,?,?)',
            [(int) $this->db->one('SELECT id FROM api_keys ORDER BY id LIMIT 1')['id'], 'abc-1', hash('sha256', $body), gmdate('Y-m-d H:i:s')]);
        $res = $this->client->postJson('/v1/send', $body, $this->headers('abc-1'));
        $this->assertSame(409, $res->status);
        $this->assertSame('idempotency_in_progress', json_decode($res->body, true)['error']['code']);
        $this->assertSame('2', $res->headers['Retry-After'] ?? null);
        $this->assertSame(0, $this->rows());
    }

    public function test_a_failure_after_delivery_keeps_the_key_reserved_so_a_retry_cannot_send_twice(): void
    {
        // Delivers every recipient except bad@dest.test, which fails; recording that failure then blows up, after one real handoff.
        $script = $this->spool . '/flaky-sendmail';
        file_put_contents($script, "#!/bin/sh\ncase \"\$*\" in *bad@dest.test*) cat >/dev/null; exit 1;; esac\nexec " . dirname(__DIR__, 2) . "/bin/fake-sendmail \"\$@\"\n");
        chmod($script, 0755);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        $this->db = $app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $app->container->instance(Sendmail::class, new Sendmail($script));
        $app->container->instance(RecipientDomains::class, new RecipientDomains($this->db, fn(string $d, string $t): ?array => $t === 'MX' ? ['mx.' . $d] : []));
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $key = (new ApiKeys($this->db))->create('a', null, 5);
        $this->db->query("CREATE TRIGGER boom BEFORE UPDATE ON messages WHEN NEW.status = 'failed' BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $client = new TestClient($app);
        $mail = ['to' => ['ok@dest.test', 'bad@dest.test']] + $this->mail();
        $h = ['authorization' => 'Bearer ' . $key, 'idempotency-key' => 'abc-1'];

        $first = $client->postJson('/v1/send', $mail, $h);
        $this->assertSame(500, $first->status);
        $this->assertSame(1, $this->spooled());
        $row = $this->db->one("SELECT response FROM idempotency_keys WHERE idem_key = 'abc-1'");
        $this->assertNotNull($row, 'the reservation survives');
        $this->assertNull($row['response']);

        $retry = $client->postJson('/v1/send', $mail, $h);
        $this->assertSame(409, $retry->status);
        $this->assertSame('idempotency_in_progress', json_decode($retry->body, true)['error']['code']);
        $this->assertSame(1, $this->spooled(), 'the retry sent nothing more');
    }

    public function test_a_crash_before_any_handoff_releases_the_key_so_a_retry_is_not_locked_out(): void
    {
        $this->db->query("CREATE TRIGGER boom BEFORE INSERT ON messages BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $first = $this->client->postJson('/v1/send', $this->mail(), $this->headers('abc-9'));
        $this->assertSame(500, $first->status);
        $this->assertSame(0, $this->spooled());
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) AS n FROM idempotency_keys WHERE idem_key = 'abc-9'")['n'], 'nothing was sent, so the key is free');

        $this->db->query('DROP TRIGGER boom');
        $retry = $this->client->postJson('/v1/send', $this->mail(), $this->headers('abc-9'));
        $this->assertSame(202, $retry->status);
        $this->assertSame(1, $this->spooled());
    }

    public function test_a_malformed_key_is_422(): void
    {
        $res = $this->client->postJson('/v1/send', $this->mail(), $this->headers('bad key!'));
        $this->assertSame(422, $res->status);
        $this->assertSame('invalid_idempotency_key', json_decode($res->body, true)['error']['code']);
        $this->assertSame(0, $this->rows());
    }

    public function test_without_the_header_two_identical_posts_send_twice(): void
    {
        $this->client->postJson('/v1/send', $this->mail(), $this->headers(null));
        $res = $this->client->postJson('/v1/send', $this->mail(), $this->headers(null));
        $this->assertSame(202, $res->status);
        $this->assertNull($res->headers['Idempotent-Replayed'] ?? null);
        $this->assertSame(2, $this->rows());
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM idempotency_keys')['n']);
    }

    public function test_an_empty_header_behaves_like_no_header(): void
    {
        $this->client->postJson('/v1/send', $this->mail(), $this->headers(''));
        $this->client->postJson('/v1/send', $this->mail(), $this->headers(''));
        $this->assertSame(2, $this->rows());
    }

    public function test_another_api_key_cannot_replay_and_sends_its_own(): void
    {
        $a = $this->client->postJson('/v1/send', $this->mail(), $this->headers('shared'));
        $b = $this->client->postJson('/v1/send', $this->mail(), $this->headers('shared', $this->other));
        $this->assertSame(202, $b->status);
        $this->assertNull($b->headers['Idempotent-Replayed'] ?? null);
        $this->assertNotSame($a->body, $b->body);
        $this->assertSame(2, $this->rows());
    }

    public function test_unauthenticated_and_invalid_json_callers_create_no_rows(): void
    {
        $this->client->postJson('/v1/send', $this->mail(), ['authorization' => 'Bearer ks_wrong', 'idempotency-key' => 'abc-1']);
        $this->client->postJson('/v1/send', '[]x', $this->headers('abc-2'));
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM idempotency_keys')['n']);
    }
}
