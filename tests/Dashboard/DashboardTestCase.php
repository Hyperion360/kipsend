<?php // tests/Dashboard/DashboardTestCase.php
namespace App\Tests\Dashboard;
use App\Mail\{ApiKeys, Sendmail};
use Kip\{App, Database};
use Kip\Http\Response;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** An in-memory app with every migration, one admin, one ordinary user and seeded mail data. */
abstract class DashboardTestCase extends TestCase
{
    protected App $app;
    protected Database $db;
    protected TestClient $admin;
    protected TestClient $member;
    protected TestClient $guest;
    protected int $domainId;

    protected function setUp(): void
    {
        $this->app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        $this->db = $this->app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->app->container->instance(Sendmail::class, new Sendmail('/bin/false'));

        $this->db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('boss@example.com', 'hash-boss', 1)");
        $this->db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('guest@example.com', 'hash-guest', 0)");
        $this->admin = (new TestClient($this->app))->actingAs(1);
        $this->member = (new TestClient($this->app))->actingAs(2);
        $this->guest = new TestClient($this->app);

        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('newsletter.test','bounces.newsletter.test','pending','2026-01-02 00:00:00')");
        $this->domainId = 1;
    }

    protected function seedMessage(string $pid, string $to, string $status = 'delivered', string $at = '2026-11-01 10:00:00', int $domain = 1, ?int $key = null, string $subject = 'Hello'): int
    {
        $this->db->query('INSERT INTO messages (public_id, domain_id, api_key_id, message_id, from_email, to_email, subject, status, size, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$pid, $domain, $key, "<$pid@example.com>", 'hi@example.com', $to, $subject, $status, 1200, $at, $at]);
        return (int) $this->db->lastInsertId();
    }

    protected function seedEvent(int $messageId, string $kind, string $reply, string $type = 'none', string $at = '2026-11-01 10:00:05'): void
    {
        $this->db->query('INSERT INTO message_events (message_id, queue_id, recipient, kind, dsn, smtp_reply, relay, type, reputation, event_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$messageId, 'Q' . $messageId . $kind, 'x@dest.test', $kind, '5.1.1', $reply, 'mx.dest.test[1.2.3.4]:25', $type, 0, $at, $at]);
    }

    protected function seedStats(string $day, int $sent, int $delivered, int $bounced, int $deferred = 0, int $complaints = 0): void
    {
        $this->db->query('INSERT INTO daily_stats (day, domain_id, sent, delivered, bounced, deferred, complaints) VALUES (?,?,?,?,?,?,?)', [$day, 1, $sent, $delivered, $bounced, $deferred, $complaints]);
    }

    protected function key(string $name = 'app', ?int $domain = null, int $limit = 200): string
    {
        return (new ApiKeys($this->db))->create($name, $domain, $limit);
    }

    protected function ok(Response $r): string
    {
        $this->assertSame(200, $r->status, substr($r->body, 0, 400));
        return $r->body;
    }
}
