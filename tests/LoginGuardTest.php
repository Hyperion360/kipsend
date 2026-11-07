<?php // tests/LoginGuardTest.php
namespace App\Tests;
use App\Ops\LoginGuard;
use Kip\{App, Auth, Database, Mailer, Session};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class LoginGuardTest extends TestCase
{
    private App $app;
    private Database $db;
    private LoginGuard $guard;

    protected function setUp(): void
    {
        $this->app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__) . '/app/views']);
        $this->db = $this->app->container->make(Database::class);
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->db->query('INSERT INTO users (email, password_hash, is_admin) VALUES (?, ?, 1)', ['boss@example.com', password_hash('right-password', PASSWORD_DEFAULT)]);
        $this->app->container->instance(Mailer::class, new Mailer([]));
        $this->guard = new LoginGuard($this->db);
    }

    public function test_five_failures_from_one_address_block_that_address_and_email_only(): void
    {
        for ($i = 0; $i < 5; $i++) $this->guard->failed('boss@example.com', '203.0.113.9', 1000);
        $this->assertTrue($this->guard->blocked('boss@example.com', '203.0.113.9', 1001));
        $this->assertFalse($this->guard->blocked('boss@example.com', '198.51.100.7', 1001), 'the real admin elsewhere is not locked');
        $this->assertFalse($this->guard->blocked('other@example.com', '203.0.113.9', 1001), 'the same address may try another email until the looser ceiling');
    }

    public function test_one_address_trying_many_emails_hits_the_looser_ceiling(): void
    {
        for ($i = 0; $i < 20; $i++) $this->guard->failed("u$i@example.com", '203.0.113.9', 1000);
        $this->assertTrue($this->guard->blocked('fresh@example.com', '203.0.113.9', 1001));
        $this->assertFalse($this->guard->blocked('fresh@example.com', '198.51.100.7', 1001));
    }

    public function test_failures_expire_after_fifteen_minutes_and_success_clears_the_pair(): void
    {
        for ($i = 0; $i < 5; $i++) $this->guard->failed('boss@example.com', '203.0.113.9', 1000);
        $this->assertFalse($this->guard->blocked('boss@example.com', '203.0.113.9', 1000 + 901));
        $this->guard->failed('boss@example.com', '203.0.113.9', 2000);
        $this->guard->cleared('boss@example.com', '203.0.113.9');
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM login_failures')['n']);
    }

    public function test_a_stranger_failing_from_another_address_cannot_lock_the_real_admin_out(): void
    {
        $store = [];
        $auth = new Auth($this->db, new Session($store));
        for ($i = 0; $i < 8; $i++) {
            if ($this->guard->blocked('boss@example.com', '203.0.113.9')) continue;
            $ok = $auth->attempt('boss@example.com', 'wrong', '203.0.113.9');
            $this->guard->settle('boss@example.com', '203.0.113.9', $ok);
        }
        $this->assertTrue($this->guard->blocked('boss@example.com', '203.0.113.9'));

        $client = new TestClient($this->app); // connects as 127.0.0.1
        $client->get('/auth/login');
        $r = $client->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password']);
        $this->assertSame(302, $r->status, 'the admin logs in');
    }

    public function test_the_login_page_still_refuses_a_blocked_address(): void
    {
        for ($i = 0; $i < 5; $i++) $this->guard->failed('boss@example.com', '127.0.0.1');
        $client = new TestClient($this->app);
        $client->get('/auth/login');
        $r = $client->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password']);
        $this->assertSame(429, $r->status, (preg_match('~class="message"[^>]*>(.*?)</p>~s', $r->body, $m) ? $m[1] : ''));
    }

    public function test_failed_logins_through_the_page_are_counted_by_address_and_email(): void
    {
        $client = new TestClient($this->app);
        $client->get('/auth/login');
        for ($i = 0; $i < 5; $i++) $client->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'nope']);
        $this->assertSame(5, (int) $this->db->one("SELECT COUNT(*) n FROM login_failures WHERE ip = '127.0.0.1' AND email = 'boss@example.com'")['n']);
        $this->assertSame(429, $client->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password'])->status);
    }
}
