<?php // tests/Controllers/AuthPagesEdgeCasesTest.php
namespace App\Tests\Controllers;
use Kip\{App, Database};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The forgot-password form page and the sign-in page with a file-backed provider health cache. */
final class AuthPagesEdgeCasesTest extends TestCase
{
    private function app(array $extra = []): App
    {
        $root = dirname(__DIR__, 2);
        $app = new App($extra + ['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => $root . '/app/views', 'base_url' => 'http://localhost:8080',
            'mail' => ['transport' => 'log', 'log_path' => sys_get_temp_dir() . '/kipsend-pages-mail.log']]);
        $db = $app->container->make(Database::class);
        foreach (glob($root . '/app/migrations/*.php') as $f) (require $f)->up($db);
        return $app;
    }

    public function test_the_forgot_page_is_a_plain_form_with_an_email_field_and_no_sent_notice(): void
    {
        $r = (new TestClient($this->app()))->get('/auth/forgot');
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('name="email"', $r->body);
        $this->assertStringContainsString('action="/auth/remind"', $r->body);
        $this->assertStringNotContainsString('If that account exists', $r->body);
    }

    public function test_the_forgot_page_works_for_a_signed_in_user_too(): void
    {
        $c = new TestClient($this->app());
        $c->actingAs(1);
        $this->assertSame(200, $c->get('/auth/forgot')->status);
    }

    public function test_a_file_backed_health_cache_serves_the_sign_in_page_with_its_provider_button(): void
    {
        $file = sys_get_temp_dir() . '/kipsend-health-' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $stub = ['client_id' => 'cid', 'client_secret' => 'sec', 'authorize_url' => 'http://127.0.0.1:9/a', 'token_url' => 'http://127.0.0.1:9/t', 'user_url' => 'http://127.0.0.1:9/u'];
            $app = $this->app(['cache_db' => ['dsn' => 'sqlite:' . $file], 'oauth' => ['probe' => false, 'providers' => ['stub' => $stub]]]);
            $r = (new TestClient($app))->get('/auth/login');
            $this->assertSame(200, $r->status);
            $this->assertStringContainsString('/oauth/start/stub', $r->body);
        } finally {
            foreach (['', '-wal', '-shm'] as $x) @unlink($file . $x);
        }
    }
}
