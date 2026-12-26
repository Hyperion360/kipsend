<?php // tests/UnsubscribeTest.php
namespace App\Tests;
use App\Mail\{ApiKeys, ApiSession, RecipientDomains, Sendmail, SendService, Suppressions, UnsubscribeIngest, UnsubscribeLinks, UnsubscribeTokens};
use App\Ops\{Retention, Services};
use Kip\{App, Database, Session};
use Kip\Http\Request;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class UnsubscribeTest extends TestCase
{
    private App $app;
    private TestClient $client;
    private Database $db;
    private string $spool;
    private string $key;
    private UnsubscribeTokens $tokens;

    protected function setUp(): void
    {
        $this->spool = sys_get_temp_dir() . '/kipsend-unsub-' . bin2hex(random_bytes(4));
        mkdir($this->spool);
        putenv('KIPSEND_SPOOL=' . $this->spool);
        $this->app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__) . '/app/views']);
        $c = $this->app->container;
        $this->db = $c->make(Database::class);
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $c->instance(Sendmail::class, new Sendmail(dirname(__DIR__) . '/bin/fake-sendmail'));
        $c->instance(RecipientDomains::class, new RecipientDomains($this->db, fn(string $d, string $t): ?array => $t === 'MX' ? ['mx.' . $d] : []));
        $this->tokens = new UnsubscribeTokens('test-secret', 'https://send.example.com');
        $c->instance(UnsubscribeTokens::class, $this->tokens);
        $c->instance(SendService::class, new SendService($this->db, $c->make(Suppressions::class), $c->make(Sendmail::class), $c->make(RecipientDomains::class), 5, $this->tokens));
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->key = (new ApiKeys($this->db))->create('test', null, 50);
        $this->client = new TestClient($this->app);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool . '/*') ?: [] as $f) unlink($f);
        rmdir($this->spool);
    }

    /** @param array<string,mixed> $extra */
    private function send(string $to, array $extra = []): string
    {
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => $to, 'subject' => 'S', 'text' => 'T'] + $extra,
            ['authorization' => 'Bearer ' . $this->key]);
        $this->assertSame(202, $res->status, $res->body);
        return json_decode($res->body, true)['messages'][0]['id'];
    }

    private function lastRaw(): string
    {
        $files = glob($this->spool . '/*.eml');
        sort($files);
        return file_get_contents(end($files));
    }

    /**
     * Sends a request the way public/index.php does: the public /u/{token} is mapped to its action first.
     * @param array<string,string> $headers
     * @param array<string,string> $post
     */
    private function call(string $method, string $uri, array $headers = [], array $post = []): \Kip\Http\Response
    {
        $req = new Request($method, UnsubscribeTokens::routeUri($uri), [], $post, [], '127.0.0.1', $headers);
        return $this->app->handle($req, ApiSession::for($req, Session::lazy(fn(): array => [])));
    }

    private function suppressed(string $email): bool
    {
        return (new Suppressions($this->db))->among([$email]) !== [];
    }

    public function test_headers_appear_only_when_requested(): void
    {
        $this->send('plain@dest.test');
        $this->assertStringNotContainsString('List-Unsubscribe', $this->lastRaw());

        $pid = $this->send('bulk@dest.test', ['unsubscribe' => true]);
        $raw = $this->lastRaw();
        $token = $this->tokens->sign($pid);
        $this->assertStringContainsString("List-Unsubscribe: <https://send.example.com/u/$token>, <mailto:unsubscribe+$token@bounces.example.com>\r\n", $raw);
        $this->assertStringContainsString("List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n", $raw);
    }

    public function test_a_relay_provider_gets_no_mailto_address(): void
    {
        $c = $this->app->container;
        $c->instance(SendService::class, new SendService($this->db, $c->make(Suppressions::class), $c->make(Sendmail::class), $c->make(RecipientDomains::class), 5, $this->tokens,
            provider: new \App\Provider\ProviderConfig('ses', region: 'us-east-1')));
        $this->client = new TestClient($this->app);
        $this->send('reader@dest.test', ['unsubscribe' => true]);
        $this->assertStringContainsString('List-Unsubscribe: <https://send.example.com/u/', $this->lastRaw());
        $this->assertStringNotContainsString('mailto:', $this->lastRaw());
    }

    public function test_flag_wins_over_caller_headers_and_must_be_boolean(): void
    {
        $this->send('bulk@dest.test', ['unsubscribe' => true, 'headers' => ['List-Unsubscribe' => '<https://evil.test/>']]);
        $this->assertStringNotContainsString('evil.test', $this->lastRaw());

        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'S', 'text' => 'T', 'unsubscribe' => ['url' => 'https://x.test']],
            ['authorization' => 'Bearer ' . $this->key]);
        $this->assertSame(422, $res->status);
    }

    public function test_without_a_secret_the_flag_is_refused_and_nothing_is_recorded(): void
    {
        $c = $this->app->container;
        $c->instance(SendService::class, new SendService($this->db, $c->make(Suppressions::class), $c->make(Sendmail::class), $c->make(RecipientDomains::class), 5, new UnsubscribeTokens(null, 'https://x.test')));
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'S', 'text' => 'T', 'unsubscribe' => true],
            ['authorization' => 'Bearer ' . $this->key]);
        $this->assertSame(500, $res->status);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM messages')['n']);
    }

    public function test_token_roundtrip_and_tampering(): void
    {
        $pid = 'msg_' . bin2hex(random_bytes(12));
        $token = $this->tokens->sign($pid);
        $this->assertSame(45, strlen($token));
        $this->assertMatchesRegularExpression('/^[a-z2-7]+$/', $token);
        $this->assertSame($pid, $this->tokens->verify($token));
        $bad = $token;
        $bad[44] = $bad[44] === 'a' ? 'b' : 'a';
        $this->assertNull($this->tokens->verify($bad));
        $this->assertNull($this->tokens->verify(substr($token, 1)));
        $this->assertNull($this->tokens->verify(''));
        $this->assertNull((new UnsubscribeTokens('other-secret', 'https://x.test'))->verify($token));
    }

    public function test_tampered_or_unknown_token_is_404_and_suppresses_nothing(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        $token = $this->tokens->sign($pid);
        $bad = substr($token, 0, 44) . ($token[44] === 'a' ? 'b' : 'a');
        $unknown = $this->tokens->sign('msg_' . str_repeat('0', 24));
        foreach ([$bad, $unknown, 'nonsense'] as $t) {
            $this->assertSame(404, $this->call('POST', "/u/$t")->status);
            $this->assertSame(404, $this->call('GET', "/u/$t")->status);
        }
        $this->assertFalse($this->suppressed('who@dest.test'));
    }

    public function test_get_shows_a_form_and_never_suppresses(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        $res = $this->call('GET', '/u/' . $this->tokens->sign($pid));
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('Unsubscribe who@dest.test?', $res->body);
        $this->assertStringContainsString('<form method="post">', $res->body);
        $this->assertFalse($this->suppressed('who@dest.test'));
    }

    public function test_post_suppresses_and_the_next_send_is_refused(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        $res = $this->call('POST', '/u/' . $this->tokens->sign($pid), [], ['List-Unsubscribe' => 'One-Click']);
        $this->assertSame(200, $res->status);
        $row = $this->db->one("SELECT * FROM suppressions WHERE email = 'who@dest.test'");
        $this->assertSame(['unsubscribe', 'one_click', null], [$row['reason'], $row['source'], $row['expires_at']]);

        $again = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'who@dest.test', 'subject' => 'S', 'text' => 'T'], ['authorization' => 'Bearer ' . $this->key]);
        $this->assertSame(422, $again->status);
        $this->assertStringContainsString('recipient_suppressed', $again->body);
    }

    public function test_one_click_emits_suppression_added_once_even_on_a_double_post(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        $uri = '/u/' . $this->tokens->sign($pid);
        $this->call('POST', $uri, [], ['List-Unsubscribe' => 'One-Click']);
        $this->call('POST', $uri, [], ['List-Unsubscribe' => 'One-Click']);
        $rows = $this->db->all("SELECT * FROM webhook_events WHERE event = 'suppression.added'");
        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) $rows[0]['domain_id']);
        $payload = json_decode($rows[0]['payload'], true);
        $this->assertStringContainsString('who@dest.test', json_encode($payload));
        $this->assertStringContainsString('one_click', json_encode($payload));
    }

    public function test_the_event_and_the_suppression_commit_together(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        // With the outbox gone the emit fails, so the suppression must roll back with it and the provider sees an error to retry.
        $this->db->query('DROP TABLE webhook_events');
        $res = $this->call('POST', '/u/' . $this->tokens->sign($pid), [], ['List-Unsubscribe' => 'One-Click']);
        $this->assertGreaterThanOrEqual(500, $res->status);
        $this->assertFalse($this->suppressed('who@dest.test'));
    }

    public function test_a_soft_bounced_address_that_unsubscribes_is_announced_again(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        (new Suppressions($this->db))->addTemporary('who@dest.test', 'soft_bounce', 'dsn', 'full', time() + 3600);
        $this->call('POST', '/u/' . $this->tokens->sign($pid), [], ['List-Unsubscribe' => 'One-Click']);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) n FROM webhook_events WHERE event = 'suppression.added'")['n']);
        $this->assertNull($this->db->one("SELECT expires_at FROM suppressions WHERE email = 'who@dest.test'")['expires_at'], 'now permanent');
    }

    public function test_provider_post_with_no_cookies_or_origin_headers_sets_no_cookie(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        $started = 0;
        $lazy = Session::lazy(function () use (&$started): array { $started++; return []; });
        $req = new Request('POST', UnsubscribeTokens::routeUri('/u/' . $this->tokens->sign($pid)), [], ['List-Unsubscribe' => 'One-Click'], [], '127.0.0.1', [], [], 'List-Unsubscribe=One-Click');
        $res = $this->app->handle($req, ApiSession::for($req, $lazy));
        $this->assertSame(200, $res->status);
        $this->assertSame(0, $started);
        foreach (array_keys($res->headers) as $name) $this->assertNotSame('set-cookie', strtolower((string) $name));
        $this->assertTrue($this->suppressed('who@dest.test'));
    }

    public function test_browser_form_post_passes_same_origin_and_shows_the_done_page(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        $res = $this->call('POST', '/u/' . $this->tokens->sign($pid), ['sec-fetch-site' => 'same-origin', 'accept' => 'text/html']);
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('You Are Unsubscribed', $res->body);
        $this->assertTrue($this->suppressed('who@dest.test'));
    }

    public function test_cross_site_browser_post_is_rejected(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        $res = $this->call('POST', '/u/' . $this->tokens->sign($pid), ['sec-fetch-site' => 'cross-site']);
        $this->assertSame(403, $res->status);
        $this->assertFalse($this->suppressed('who@dest.test'));
    }

    public function test_unsubscribing_twice_is_fine_and_keeps_a_stronger_reason(): void
    {
        $pid = $this->send('who@dest.test', ['unsubscribe' => true]);
        $url = '/u/' . $this->tokens->sign($pid);
        $this->assertSame(200, $this->call('POST', $url)->status);
        $this->assertSame(200, $this->call('POST', $url)->status);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM suppressions WHERE email = 'who@dest.test'")['n']);

        $pid2 = $this->send('mad@dest.test', ['unsubscribe' => true]);
        (new Suppressions($this->db))->addPermanent('mad@dest.test', 'complaint', 'fbl');
        $this->call('POST', '/u/' . $this->tokens->sign($pid2));
        $this->assertSame('complaint', $this->db->one("SELECT reason FROM suppressions WHERE email = 'mad@dest.test'")['reason']);
    }

    /** Runs the daily clean-up as it would run that many days from now. */
    private function retain(int $daysLater, int $retentionDays = 30, int $chunk = Retention::CHUNK, int $linkDays = UnsubscribeLinks::DAYS): void
    {
        (new Retention($this->db, $chunk))->run($retentionDays, time() + $daysLater * 86400, $linkDays);
    }

    private function rows(string $table): int
    {
        return (int) $this->db->one("SELECT COUNT(*) AS n FROM $table")['n'];
    }

    public function test_both_links_still_work_after_the_message_is_deleted(): void
    {
        $web = '/u/' . $this->tokens->sign($this->send('web@dest.test', ['unsubscribe' => true]));
        $mail = $this->tokens->sign($this->send('mail@dest.test', ['unsubscribe' => true]));
        $this->retain(40, linkDays: 90);
        $this->assertSame(0, $this->rows('messages'));

        $this->assertStringContainsString('Unsubscribe web@dest.test?', $this->call('GET', $web)->body);
        $this->assertSame(200, $this->call('POST', $web)->status);
        $ingest = new UnsubscribeIngest($this->db, new Suppressions($this->db), $this->tokens);
        $this->assertSame('recorded', $ingest->handle("unsubscribe+$mail@bounces.example.com"));

        $this->assertTrue($this->suppressed('web@dest.test'));
        $this->assertTrue($this->suppressed('mail@dest.test'));
        $this->assertSame([1, 1], array_column($this->db->all("SELECT domain_id FROM webhook_events WHERE event = 'suppression.added' ORDER BY id"), 'domain_id'));
    }

    public function test_a_link_works_for_30_days_by_default_and_is_then_forgotten(): void
    {
        $url = '/u/' . $this->tokens->sign($this->send('who@dest.test', ['unsubscribe' => true]));
        $this->retain(29);
        $this->assertSame(200, $this->call('GET', $url)->status);
        $this->retain(31);
        $this->assertSame(404, $this->call('GET', $url)->status);
        $this->assertSame(0, $this->rows('unsubscribe_links'));
    }

    public function test_the_operator_can_keep_links_working_longer(): void
    {
        $url = '/u/' . $this->tokens->sign($this->send('who@dest.test', ['unsubscribe' => true]));
        $this->retain(89, linkDays: 90);
        $this->assertSame(200, $this->call('GET', $url)->status);
        $this->retain(91, linkDays: 90);
        $this->assertSame(404, $this->call('GET', $url)->status);
    }

    public function test_a_link_is_never_forgotten_while_its_message_is_still_in_the_history(): void
    {
        $this->send('who@dest.test', ['unsubscribe' => true]);
        foreach ([1, 0, -5] as $tooShort) {
            $this->retain(29, linkDays: $tooShort);
            $this->assertSame(1, $this->rows('unsubscribe_links'), "linkDays $tooShort");
        }
    }

    public function test_the_daily_job_uses_the_configured_link_lifetime(): void
    {
        $this->send('who@dest.test', ['unsubscribe' => true]);
        $in40Days = ['clock' => fn() => time() + 40 * 86400];
        (new Services($this->db, ['kipsend' => ['unsubscribe_days' => 90]], $in40Days))->tasks()['daily']['retention']();
        $this->assertSame(1, $this->rows('unsubscribe_links'));
        (new Services($this->db, ['kipsend' => []], $in40Days))->tasks()['daily']['retention']();
        $this->assertSame(0, $this->rows('unsubscribe_links'));
    }

    public function test_the_link_lifetime_comes_from_the_environment_and_defaults_to_30_days(): void
    {
        $config = fn(): mixed => (require dirname(__DIR__) . '/config.php')['kipsend']['unsubscribe_days'] ?? null;
        $this->assertSame(30, $config());
        putenv('KIPSEND_UNSUBSCRIBE_DAYS=365');
        try {
            $this->assertSame(365, $config());
        } finally {
            putenv('KIPSEND_UNSUBSCRIBE_DAYS');
        }
    }

    public function test_expired_links_are_cleared_over_several_chunks(): void
    {
        foreach (range(1, 5) as $i) $this->send("r$i@dest.test", ['unsubscribe' => true]);
        $this->retain(366, chunk: 2);
        $this->assertSame(0, $this->rows('unsubscribe_links'));
    }

    public function test_only_mail_that_carried_a_link_is_remembered(): void
    {
        (new Suppressions($this->db))->addPermanent('gone@dest.test', 'complaint', 'fbl');
        $this->send('plain@dest.test');
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => ['gone@dest.test', 'bulk@dest.test'], 'subject' => 'S', 'text' => 'T', 'unsubscribe' => true],
            ['authorization' => 'Bearer ' . $this->key]);
        $this->assertSame(202, $res->status, $res->body);

        $this->assertSame([['to_email' => 'bulk@dest.test', 'domain_id' => 1]], $this->db->all('SELECT to_email, domain_id FROM unsubscribe_links'));
    }

    public function test_mail_sent_before_links_were_remembered_still_unsubscribes(): void
    {
        $url = '/u/' . $this->tokens->sign($this->send('old@dest.test', ['unsubscribe' => true]));
        $this->db->query('DELETE FROM unsubscribe_links');
        $this->assertSame(200, $this->call('POST', $url)->status);
        $this->assertTrue($this->suppressed('old@dest.test'));
    }

    public function test_the_link_record_and_the_message_commit_together(): void
    {
        $this->db->query('DROP TABLE unsubscribe_links');
        $res = $this->client->postJson('/v1/send', ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'S', 'text' => 'T', 'unsubscribe' => true],
            ['authorization' => 'Bearer ' . $this->key]);
        $this->assertSame(500, $res->status);
        $this->assertSame(0, $this->rows('messages'));
        $this->assertSame([], glob($this->spool . '/*.eml'));
    }

    public function test_a_removed_domain_does_not_break_an_old_link(): void
    {
        $url = '/u/' . $this->tokens->sign($this->send('who@dest.test', ['unsubscribe' => true]));
        $this->retain(40, linkDays: 90);
        $this->db->query('DELETE FROM daily_stats');
        $this->db->query('DELETE FROM domains');
        $this->assertSame(200, $this->call('POST', $url)->status);
        $this->assertTrue($this->suppressed('who@dest.test'));
    }

    public function test_the_u_prefix_is_rate_limited_in_shipped_config(): void
    {
        $config = require dirname(__DIR__) . '/config.php';
        $this->assertArrayHasKey('u', $config['rate_limit']);
    }
}
