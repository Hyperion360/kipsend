<?php // tests/Webhooks/ScreenTest.php
namespace App\Tests\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;

final class ScreenTest extends WebhookTestCase
{
    /** @return array<string,array{string}> */
    public static function pages(): array
    {
        return ['list' => ['/webhooks'], 'detail' => ['/webhooks/show/1']];
    }

    #[DataProvider('pages')]
    public function test_a_guest_is_sent_to_login_and_a_non_admin_gets_403(string $path): void
    {
        $this->hook();
        $r = $this->guest->get($path);
        $this->assertSame([302, '/auth/login'], [$r->status, $r->headers['Location']]);
        $m = $this->member->get($path);
        $this->assertSame(403, $m->status);
        $this->assertStringNotContainsString('hooks.example.org', $m->body);
    }

    public function test_every_write_is_closed_to_a_non_admin_and_a_guest(): void
    {
        $this->hook();
        $writes = [['/webhooks/create', ['url' => 'https://hooks.example.org/x', 'events' => ['message.bounced']]], ['/webhooks/disable/1', []],
            ['/webhooks/enable/1', []], ['/webhooks/delete/1', []], ['/webhooks/test/1', []], ['/webhooks/redeliver/1', []]];
        foreach ($writes as [$path, $data]) {
            $this->assertSame(403, $this->member->postWithToken($path, $data)->status, $path);
            $this->assertSame(302, $this->guest->post($path, $data)->status, $path);
        }
        $this->assertSame(1, $this->rowCount('webhooks'));
        $this->assertSame(1, (int) $this->db->one('SELECT active FROM webhooks')['active']);
        $this->assertSame(0, $this->rowCount('webhook_deliveries'));
    }

    public function test_a_post_without_the_csrf_token_is_refused(): void
    {
        $this->assertSame(403, $this->admin->post('/webhooks/create', ['url' => 'https://hooks.example.org/x', 'events' => ['message.bounced']])->status);
        $this->assertSame(0, $this->rowCount('webhooks'));
    }

    public function test_the_secret_is_shown_once_with_no_store(): void
    {
        $r = $this->admin->postWithToken('/webhooks/create', ['url' => 'https://hooks.example.org/in', 'events' => ['message.bounced', 'message.delivered'], 'domain_id' => '1']);
        $this->assertSame(200, $r->status, 'rendered from the POST, not a redirect');
        $this->assertSame('no-store', $r->headers['Cache-Control']);
        $this->assertSame(1, preg_match('/whsec_[0-9a-f]{48}/', $r->body, $m));
        $secret = $m[0];
        $this->assertSame($secret, $this->db->one('SELECT secret FROM webhooks')['secret']);
        $this->assertSame(['message.delivered,message.bounced'], array_column($this->db->all('SELECT events FROM webhooks'), 'events'), 'stored in the canonical order');

        foreach (['/webhooks', '/webhooks/show/1', '/dashboard'] as $path) {
            $this->assertStringNotContainsString($secret, $this->ok($this->admin->get($path)), $path);
        }
    }

    public function test_create_needs_an_event_and_a_real_domain_and_ignores_unknown_events(): void
    {
        foreach ([['events' => []], ['events' => ['made.up']], ['events' => ['message.bounced'], 'domain_id' => '99']] as $bad) {
            $this->assertSame(302, $this->admin->postWithToken('/webhooks/create', ['url' => 'https://hooks.example.org/x'] + $bad)->status);
        }
        $this->assertSame(0, $this->rowCount('webhooks'));
        $this->admin->postWithToken('/webhooks/create', ['url' => 'https://hooks.example.org/x', 'events' => ['message.bounced', 'made.up']]);
        $this->assertSame('message.bounced', $this->db->one('SELECT events FROM webhooks')['events']);
    }

    public function test_the_list_shows_the_last_delivery_and_plain_english_when_empty(): void
    {
        $this->assertStringContainsString('No webhooks yet', $this->ok($this->admin->get('/webhooks')));
        $this->hook();
        $this->assertStringContainsString('Nothing sent yet', $this->ok($this->admin->get('/webhooks')));
        $this->emitDelivered();
        $this->answers = [['status' => 500, 'body' => 'oops', 'error' => null]];
        $this->dispatcher->tick(1_800_000_000);
        $list = $this->ok($this->admin->get('/webhooks'));
        $this->assertStringContainsString('Failed, retrying', $list);
        $this->assertStringContainsString('HTTP 500', $list);
    }

    public function test_a_delivery_state_has_the_same_colour_on_the_list_and_the_detail_page(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 200, 'body' => 'ok', 'error' => null]];
        $this->dispatcher->tick(1_800_000_000);
        foreach (['delivered' => 'ok', 'failed' => 'warn', 'dead' => 'bad'] as $state => $tone) {
            $this->db->query('UPDATE webhook_deliveries SET state = ?', [$state]);
            foreach (['/webhooks', '/webhooks/show/1'] as $path) {
                $this->assertMatchesRegularExpression('~ks-badge--' . $tone . '">(Delivered|Failed, retr[a-z]+|Dead)</span>~', $this->ok($this->admin->get($path)), "$state on $path");
            }
        }
        $this->db->query("UPDATE webhook_deliveries SET state = 'pending'");
        $this->assertStringContainsString('ks-badge--warn">Waiting</span>', $this->ok($this->admin->get('/webhooks/show/1')));
    }

    public function test_the_buttons_switch_off_on_test_redeliver_and_delete(): void
    {
        $this->hook();
        $this->admin->postWithToken('/webhooks/disable/1');
        $this->assertSame(0, (int) $this->db->one('SELECT active FROM webhooks')['active']);
        $this->assertStringContainsString('Turn On', $this->ok($this->admin->get('/webhooks')));
        $this->admin->postWithToken('/webhooks/enable/1');
        $this->assertSame(1, (int) $this->db->one('SELECT active FROM webhooks')['active']);

        $this->assertSame(302, $this->admin->postWithToken('/webhooks/test/1')->status);
        $this->assertSame(1, $this->rowCount('webhook_deliveries'));
        $this->dispatcher->tick(1_800_000_000);
        $detail = $this->ok($this->admin->get('/webhooks/show/1'));
        $this->assertStringContainsString('webhook.test', $detail);
        $this->assertStringContainsString('Send Test Event', $detail);

        $this->admin->postWithToken('/webhooks/redeliver/1');
        $this->assertSame(2, $this->rowCount('webhook_deliveries'));
        $this->assertStringContainsString('Redeliver', $this->ok($this->admin->get('/webhooks/show/1')));

        $this->admin->postWithToken('/webhooks/delete/1');
        $this->assertSame([0, 0], [$this->rowCount('webhooks'), $this->rowCount('webhook_deliveries')]);
        $this->assertSame(404, $this->admin->get('/webhooks/show/1')->status);
        $this->assertSame(404, $this->admin->postWithToken('/webhooks/test/1')->status);
        $this->assertSame(404, $this->admin->postWithToken('/webhooks/redeliver/77')->status);
        $this->assertSame(404, $this->admin->postWithToken('/webhooks/enable/1')->status);
    }

    public function test_the_detail_page_shows_status_duration_excerpt_and_error(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 502, 'body' => '<b>Bad gateway</b>', 'error' => null]];
        $this->dispatcher->tick(1_800_000_000);
        $page = $this->ok($this->admin->get('/webhooks/show/1'));
        $this->assertStringContainsString('502', $page);
        $this->assertStringContainsString('&lt;b&gt;Bad gateway&lt;/b&gt;', $page, 'the endpoint reply is escaped');
        $this->assertStringContainsString('The endpoint answered HTTP 502.', $page);
        $this->assertStringContainsString('Failed, retried', $page);
        $this->assertStringContainsString('Waiting', $page);
        $this->assertMatchesRegularExpression('~\d+ ms~', $page);
    }

    /** @param array<string,string> $query */
    private function budget(string $path): void
    {
        $sql = [];
        $this->db->onQuery(function (string $q) use (&$sql): void { $sql[] = $q; });
        $res = $this->admin->get($path);
        $this->db->onQuery(static fn () => null);
        $this->assertSame(200, $res->status, substr($res->body, 0, 300));
        $page = array_values(array_filter($sql, fn ($q) => !preg_match('/FROM users\b/', $q)));
        $this->assertCount(1, $page, "$path ran: " . implode(' | ', $page));
        $plan = implode("\n", array_column($this->db->all('EXPLAIN QUERY PLAN ' . $page[0], array_fill(0, substr_count($page[0], '?'), 1)), 'detail'));
        $this->assertDoesNotMatchRegularExpression('/^SCAN (webhook_events|webhook_deliveries|messages)$/m', $plan, $path);
    }

    public function test_the_list_and_the_detail_page_are_one_query_each(): void
    {
        $this->hook();
        $this->hook(['message.bounced'], 2, 'https://hooks.example.org/two');
        for ($i = 1; $i <= 3; $i++) $this->emitDelivered(sprintf('msg_%024d', $i));
        $this->answers = [['status' => 500, 'body' => '', 'error' => null]];
        $this->dispatcher->tick(1_800_000_000);
        $this->budget('/webhooks');
        $this->budget('/webhooks/show/1');
        $this->db->query('DELETE FROM webhook_deliveries');
        $this->budget('/webhooks/show/1'); // no deliveries yet still renders from one query
    }

    public function test_a_list_inside_the_events_list_is_ignored_without_a_warning(): void
    {
        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings): bool { $warnings[] = $message; return true; });
        try {
            $this->admin->postWithToken('/webhooks/create', ['url' => 'https://hooks.example.org/x', 'events' => [['x'], 'message.bounced']]);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertSame('message.bounced', $this->db->one('SELECT events FROM webhooks')['events']);
    }
}
