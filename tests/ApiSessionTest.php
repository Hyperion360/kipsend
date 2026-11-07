<?php // tests/ApiSessionTest.php
namespace App\Tests;
use App\Mail\ApiSession;
use Kip\{App, Session};
use Kip\Http\Request;
use PHPUnit\Framework\TestCase;

final class ApiSessionTest extends TestCase
{
    private int $started = 0;

    private function lazy(): Session
    {
        return Session::lazy(function (): array { $this->started++; return []; });
    }

    private function app(): App
    {
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__) . '/app', 'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__) . '/app/views']);
        $db = $app->container->make(\Kip\Database::class);
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.php') as $f) (require $f)->up($db);
        $app->container->instance(\App\Mail\Sendmail::class, new \App\Mail\Sendmail('/bin/false'));
        return $app;
    }

    public function test_v1_requests_never_start_the_real_session(): void
    {
        $app = $this->app();
        $req = new Request('POST', '/v1/send', [], [], [], '127.0.0.1', ['content-type' => 'application/json'], [], '{}');
        $session = ApiSession::for($req, $this->lazy());
        $res = $app->handle($req, $session);
        $this->assertSame(401, $res->status);
        $this->assertSame(0, $this->started, 'the guest CSRF check must not open a session on the API');
        foreach (array_keys($res->headers) as $name) $this->assertNotSame('set-cookie', strtolower((string) $name));
    }

    public function test_other_routes_keep_the_lazy_session(): void
    {
        $lazy = $this->lazy();
        $this->assertSame($lazy, ApiSession::for(new Request('POST', '/auth/login', [], [], [], '127.0.0.1'), $lazy));
        $this->assertSame($lazy, ApiSession::for(new Request('GET', '/v10', [], [], [], '127.0.0.1'), $lazy));
    }

    public function test_the_unlazy_check_would_have_started_it(): void
    {
        // Control: with the lazy session, a non-GET to the same route does start it.
        $app = $this->app();
        $req = new Request('POST', '/v1/send', [], [], [], '127.0.0.1', ['content-type' => 'application/json'], [], '{}');
        $app->handle($req, $this->lazy());
        $this->assertSame(1, $this->started);
    }
}
