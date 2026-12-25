<?php // tests/Webhooks/RotateTest.php
namespace App\Tests\Webhooks;
use App\Webhooks\Dispatcher;
use Kip\{App, Database, RequestLog};
use Kip\Testing\TestClient;

final class RotateTest extends WebhookTestCase
{
    private function secret(): string
    {
        return $this->db->one('SELECT secret FROM webhooks')['secret'];
    }

    public function test_rotate_replaces_the_secret_and_shows_it_once(): void
    {
        $this->hook();
        $old = $this->secret();
        $this->assertStringContainsString('action="/webhooks/rotate/1"', $this->ok($this->admin->get('/webhooks/show/1')));
        $r = $this->admin->postWithToken('/webhooks/rotate/1', []);
        $this->assertSame(200, $r->status);
        $this->assertSame('no-store', $r->headers['Cache-Control']);
        $new = $this->secret();
        $this->assertNotSame($old, $new);
        $this->assertMatchesRegularExpression('/^whsec_[0-9a-f]{48}$/', $new);
        $this->assertStringContainsString($new, $r->body);
        $this->assertStringContainsString('<h1>New Signing Secret</h1>', $r->body);
        $this->assertStringNotContainsString($new, $this->ok($this->admin->get('/webhooks/show/1')));
    }

    public function test_the_new_secret_page_says_what_still_accepts_the_old_one(): void
    {
        $this->hook();
        $body = $this->admin->postWithToken('/webhooks/rotate/1', [])->body;
        $this->assertStringContainsString('until you do, your app still accepts the old one and rejects new requests.', $body);
        $this->assertStringContainsString('Failed deliveries are retried for about eight and a half hours.', $body);
        $this->assertStringContainsString('Reloading makes another new secret.', $body);
        $this->assertStringNotContainsString('stopped working', $body);
    }

    public function test_rotate_is_closed_to_guests_members_and_missing_tokens(): void
    {
        $this->hook();
        $old = $this->secret();
        $this->assertSame(403, $this->member->postWithToken('/webhooks/rotate/1', [])->status);
        $this->assertSame(302, $this->guest->post('/webhooks/rotate/1', [])->status);
        $this->assertSame(403, $this->admin->post('/webhooks/rotate/1', [])->status);
        $this->assertSame(403, $this->admin->post('/webhooks/rotate/1', ['_token' => 'wrong'])->status);
        $this->assertSame($old, $this->secret());
    }

    public function test_rotate_is_post_only(): void
    {
        $this->hook();
        $old = $this->secret();
        $this->assertSame(405, $this->admin->get('/webhooks/rotate/1', ['_token' => $this->admin->csrfToken()])->status);
        $this->assertSame($old, $this->secret());
    }

    public function test_rotating_a_missing_webhook_is_404(): void
    {
        $this->assertSame(404, $this->admin->postWithToken('/webhooks/rotate/99', [])->status);
    }

    public function test_a_waiting_delivery_is_signed_with_the_new_secret(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->dispatcher->fanOut();
        $new = $this->registry->rotate(1);
        $this->dispatcher->deliverDue();
        $request = $this->sent[0];
        $this->assertSame('sha256=' . Dispatcher::sign($this->header($request, 'X-Kipsend-Timestamp'), $request['body'], $new),
            $this->header($request, 'X-Kipsend-Signature'));
    }

    /** A production app, so failures go to the error log, with the request log switched on. */
    public function test_the_secret_is_never_logged(): void
    {
        $this->hook();
        $app = new App(['env' => 'prod', 'db' => ['dsn' => 'sqlite::memory:'], 'log_db' => ['dsn' => 'sqlite::memory:'],
            'app_dir' => dirname(__DIR__, 2) . '/app', 'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        $app->container->instance(Database::class, $this->db);
        $admin = (new TestClient($app))->actingAs(1);
        $file = $this->tmp . '/error.log';
        $before = ini_set('error_log', $file);
        try {
            $this->assertSame(200, $admin->postWithToken('/webhooks/rotate/1', [])->status);
            $new = $this->secret();
            // A failing write is the path that logs a stack trace.
            $this->db->exec("CREATE TRIGGER no_rotate BEFORE UPDATE ON webhooks BEGIN SELECT RAISE(ABORT, 'write refused'); END");
            $this->assertSame(500, $admin->postWithToken('/webhooks/rotate/1', [])->status);
        } finally {
            ini_set('error_log', (string) $before);
        }
        $errors = (string) file_get_contents($file);
        $this->assertStringContainsString('write refused', $errors);
        $this->assertStringNotContainsString('whsec_', $errors);
        $requests = $app->container->make(RequestLog::class)->recent(10);
        $this->assertNotSame([], $requests);
        $this->assertStringNotContainsString($new, json_encode($requests));
    }
}
