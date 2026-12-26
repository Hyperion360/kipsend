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
    private App $app;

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
        $this->app = $app;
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

    public function test_rows_that_do_not_count_toward_the_daily_limit_still_hit_a_row_ceiling(): void
    {
        $keyId = (int) $this->db->one('SELECT id FROM api_keys LIMIT 1')['id'];
        $domainId = (int) $this->db->one('SELECT id FROM domains LIMIT 1')['id'];
        $stamp = gmdate('Y-m-d H:i:s');
        // The ceiling is max(1000, 5 x daily_limit); this key's limit is 5, so 1000. Suppressed rows never touch the daily limit.
        $this->db->begin();
        for ($i = 0; $i < 990; $i++) {
            $this->db->query(
                "INSERT INTO messages (public_id, domain_id, api_key_id, message_id, from_email, to_email, subject, status, detail, size, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
                ["msg_f$i", $domainId, $keyId, "msg_f$i@example.com", 'hi@example.com', "f$i@dest.test", 's', 'suppressed', 'bounce', 0, $stamp, $stamp]
            );
        }
        $this->db->commit();
        $this->assertSame(202, $this->send(['to' => 'ok1@dest.test'])->status);
        $many = array_map(fn($i) => "m$i@dest.test", range(1, 11));
        foreach ($many as $addr) $this->suppress->add($addr, 'hard_bounce', 'test');
        $res = $this->send(['to' => $many]);
        $this->assertSame(429, $res->status);
        $this->assertSame('abuse_limit', $this->errorCode($res));
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) AS n FROM messages WHERE to_email LIKE 'm%@dest.test'")['n']);
    }

    public function test_an_over_limit_key_is_refused_before_any_dns_lookup(): void
    {
        for ($i = 0; $i < 5; $i++) $this->send(['to' => "u$i@dest.test"]);
        $lookups = 0;
        $this->dns = [];
        $svc = new \App\Mail\SendService($this->db, $this->suppress, new Sendmail(dirname(__DIR__) . '/bin/fake-sendmail'),
            new RecipientDomains($this->db, function () use (&$lookups): array { $lookups++; return ['mx.test']; }));
        $key = $this->db->one('SELECT * FROM api_keys LIMIT 1');
        try {
            $svc->send($key, ['from' => 'hi@example.com', 'to' => array_map(fn($i) => "x@fresh$i.test", range(1, 20)), 'subject' => 's', 'text' => 't']);
            $this->fail('expected a 429');
        } catch (\App\Mail\ApiError $e) {
            $this->assertSame('daily_limit', $e->errorCode);
        }
        $this->assertSame(0, $lookups);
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

    /** Runs $act just before the Nth suppression lookup: 1 is the early check, 2+ are the per-recipient re-checks before handoff. */
    private function onSuppressionRead(int $nth, callable $act): void
    {
        $seen = 0;
        $this->db->onQuery(function (string $sql) use (&$seen, $nth, $act): void {
            if (str_starts_with($sql, 'SELECT email, reason FROM suppressions') && ++$seen === $nth) $act();
        });
    }

    /** Runs $act when the recording transaction takes the write lock, after the early checks passed. */
    private function onWriteLock(int $nth, callable $act): void
    {
        $seen = 0;
        $this->db->onQuery(function (string $sql) use (&$seen, $nth, $act): void {
            if ($sql === 'DELETE FROM settings WHERE 0' && ++$seen === $nth) $act();
        });
    }

    public function test_recipient_cap_is_rechecked_under_the_write_lock(): void
    {
        $big = (new ApiKeys($this->db))->create('big', null, 100);
        $recent = gmdate('Y-m-d H:i:s');
        // Another request lands five rows after our early check but before we hold the lock.
        $this->onWriteLock(1, function () use ($recent): void {
            for ($i = 0; $i < 5; $i++) {
                $this->db->query("INSERT INTO messages (public_id, domain_id, message_id, from_email, to_email, subject, status, created_at, updated_at) VALUES (?,1,?,'hi@example.com','a@dest.test','s','queued',?,?)", ["race$i", "race$i@x", $recent, $recent]);
            }
        });
        $res = $this->send([], $big);
        $this->assertSame(429, $res->status);
        $this->assertSame('recipient_rate', $this->errorCode($res));
        $this->assertSame([], $this->spooled());
        // The refused request recorded nothing (the simulated rows share its transaction, so they roll back too).
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) AS n FROM messages WHERE public_id LIKE 'msg_%'")['n']);
    }

    public function test_suppression_added_just_before_handoff_stops_that_recipient_only(): void
    {
        $big = (new ApiKeys($this->db))->create('big', null, 100);
        // Added after the early check, before the first handoff; the re-check before b's handoff sees it.
        $this->onSuppressionRead(2, fn() => $this->suppress->add('b@dest.test', 'hard_bounce', 'test'));
        $res = $this->send(['to' => ['a@dest.test', 'b@dest.test']], $big);
        $this->assertSame(202, $res->status);
        $this->assertSame(['queued', 'suppressed'], array_column(json_decode($res->body, true)['messages'], 'status'));
        $this->assertCount(1, $this->spooled());
        $row = $this->db->one("SELECT status, detail FROM messages WHERE to_email = 'b@dest.test'");
        $this->assertSame(['suppressed', 'hard_bounce'], [$row['status'], $row['detail']]);
    }

    public function test_the_only_recipient_suppressed_before_handoff_is_422(): void
    {
        $this->onSuppressionRead(2, fn() => $this->suppress->add('a@dest.test', 'hard_bounce', 'test'));
        $res = $this->send();
        $this->assertSame(422, $res->status);
        $this->assertSame('recipient_suppressed', $this->errorCode($res));
        $this->assertSame([], $this->spooled());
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

    public function test_postfix_mode_adds_no_ses_or_kipsend_id_header(): void
    {
        $this->assertSame(202, $this->send()->status);
        $raw = file_get_contents($this->spooled()[0]);
        $this->assertStringNotContainsString('X-SES-', $raw);
        $this->assertStringNotContainsString('X-Kipsend-Id', $raw);
    }

    public function test_relay_mode_adds_the_configuration_set_and_the_public_id(): void
    {
        $this->app->container->instance(\App\Provider\ProviderConfig::class, new \App\Provider\ProviderConfig('ses', null, 'us-east-1', 'ks'));
        $res = $this->send();
        $this->assertSame(202, $res->status);
        $pid = json_decode($res->body, true)['messages'][0]['id'];
        $raw = file_get_contents($this->spooled()[0]);
        $this->assertStringContainsString("\r\nX-SES-CONFIGURATION-SET: ks\r\n", $raw);
        $this->assertStringContainsString("\r\nX-Kipsend-Id: $pid\r\n", $raw);
    }

    public function test_the_service_built_the_way_index_php_builds_it_honours_relay_mode(): void
    {
        $c = $this->app->container;
        $c->instance(\App\Provider\ProviderConfig::class, new \App\Provider\ProviderConfig('ses', null, 'us-east-1', 'ks'));
        $c->instance(\App\Mail\UnsubscribeTokens::class, new \App\Mail\UnsubscribeTokens('secret', 'https://x.test'));
        $c->instance(\App\Mail\SendService::class, \App\Mail\SendServiceFactory::make($c, []));
        $this->assertSame(202, $this->send()->status);
        $this->assertStringContainsString("\r\nX-SES-CONFIGURATION-SET: ks\r\n", file_get_contents($this->spooled()[0]));
    }

    public function test_a_fresh_install_holds_sending_to_the_configured_warm_up_start(): void
    {
        $c = $this->app->container;
        $c->instance(\App\Mail\UnsubscribeTokens::class, new \App\Mail\UnsubscribeTokens('secret', 'https://x.test'));
        $c->instance(\App\Mail\SendService::class, \App\Mail\SendServiceFactory::make($c, ['warmup_start' => 1]));
        $this->assertSame(202, $this->send()->status);
        $second = $this->send(['to' => 'b@dest.test']);
        $this->assertSame(429, $second->status, 'nothing has stored a cap yet, so the configured start applies');
        $this->assertSame('warmup_limit', $this->errorCode($second));
    }

    public function test_a_caller_cannot_supply_x_kipsend_id(): void
    {
        $res = $this->send(['headers' => ['X-Kipsend-Id' => 'x']]);
        $this->assertSame(422, $res->status);
        $this->assertSame('header_not_allowed', $this->errorCode($res));
        $res = $this->send(['headers' => ['X-SES-CONFIGURATION-SET' => 'evil']]);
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

    public function test_quoted_and_bracketed_addresses_are_refused_everywhere(): void
    {
        foreach (['"a\\\\"@dest.test', 'a@[192.0.2.1]', '"a b"@dest.test'] as $bad) {
            $res = $this->send(['to' => $bad]);
            $this->assertSame(422, $res->status, $bad);
            $this->assertSame('invalid_to', $this->errorCode($res));
            $this->assertSame('invalid_reply_to', $this->errorCode($this->send(['reply_to' => $bad])));
            $this->assertSame('invalid_from', $this->errorCode($this->send(['from' => $bad])));
        }
        $this->assertSame([], $this->spooled());
        $this->assertSame(202, $this->send(['to' => 'first.last+tag@dest.test'])->status, 'ordinary plus-addresses still work');
    }

    public function test_an_oversized_sender_is_refused_in_both_forms(): void
    {
        $name = str_repeat('n', 201);
        foreach ([
            "$name <hi@example.com>",
            ['email' => 'hi@example.com', 'name' => $name],
            'n' . str_repeat(' ', 1000) . '<hi@example.com>',
        ] as $from) {
            $res = $this->send(['from' => $from]);
            $this->assertSame(422, $res->status);
            $this->assertSame('invalid_from', $this->errorCode($res));
        }
        $this->assertSame([], $this->spooled());

        $longest = str_repeat('n', 200);
        $this->assertSame(202, $this->send(['from' => "$longest <hi@example.com>"])->status);
        $this->assertSame(202, $this->send(['from' => ['email' => 'hi@example.com', 'name' => $longest]])->status);
    }

    public function test_a_from_string_of_spaces_is_refused_quickly(): void
    {
        $from = str_repeat(' ', 998) . '<>';
        $start = microtime(true);
        for ($i = 0; $i < 20; $i++) $this->assertSame(422, $this->send(['from' => $from])->status);
        // Backtracking over the leading spaces took over 1.5 s for these; without it, a few milliseconds.
        $this->assertLessThan(0.75, microtime(true) - $start);
    }

    public function test_get_message_returns_status_events_with_reply_and_dsn_and_the_content_score(): void
    {
        $pid = json_decode($this->send()->body, true)['messages'][0]['id'];
        $id = (int) $this->db->one('SELECT id FROM messages WHERE public_id = ?', [$pid])['id'];
        $this->db->query('UPDATE messages SET status = ?, spam_score = 62, spam_rating = ?, spam_categories = ? WHERE id = ?', ['bounced', 'Okay', '{"urgency":2}', $id]);
        foreach ([['deferred', '4.2.2', '452 mailbox full', 'soft', '2026-11-01 10:00:05'], ['bounced', '5.1.1', '550 no such user', 'hard', '2026-11-01 10:05:00']] as [$kind, $dsn, $reply, $type, $at]) {
            $this->db->query('INSERT INTO message_events (message_id, queue_id, recipient, kind, dsn, smtp_reply, relay, type, reputation, event_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$id, 'Q1', 'a@dest.test', $kind, $dsn, $reply, 'mx.dest.test[192.0.2.9]:25', $type, 0, $at, $at]);
        }
        $get = json_decode($this->client->get('/v1/messages/' . $pid, [], $this->auth())->body, true);
        $this->assertSame(['bounced', $pid], [$get['status'], $get['id']]);
        $this->assertSame(['deferred', 'bounced'], array_column($get['events'], 'kind'), 'oldest first');
        $this->assertSame(['recipient' => 'a@dest.test', 'kind' => 'bounced', 'type' => 'hard', 'dsn' => '5.1.1', 'smtp_reply' => '550 no such user', 'relay' => 'mx.dest.test[192.0.2.9]:25', 'event_at' => '2026-11-01 10:05:00'], $get['events'][1]);
        $this->assertSame(['score' => 62, 'rating' => 'Okay', 'categories' => ['urgency' => 2]], $get['content']);
    }

    public function test_get_message_without_a_score_has_null_content_and_no_events_and_other_keys_get_404(): void
    {
        $pid = json_decode($this->send()->body, true)['messages'][0]['id'];
        $get = json_decode($this->client->get('/v1/messages/' . $pid, [], $this->auth())->body, true);
        $this->assertSame([], $get['events']);
        $this->assertNull($get['content']);
        $other = (new ApiKeys($this->db))->create('other');
        $this->assertSame(404, $this->client->get('/v1/messages/' . $pid, [], $this->auth($other))->status);
        $this->assertSame(401, $this->client->get('/v1/messages/' . $pid)->status);
    }


    public function test_get_message_returns_a_long_non_ascii_subject_cut_between_characters(): void
    {
        $pid = json_decode($this->send(['subject' => str_repeat('é', 200)])->body, true)['messages'][0]['id'];
        $res = $this->client->get('/v1/messages/' . $pid, [], $this->auth());
        $this->assertSame(200, $res->status);
        $this->assertSame(str_repeat('é', 127), json_decode($res->body, true)['subject']);
    }

    public function test_get_message_stays_readable_when_a_stored_row_holds_broken_text(): void
    {
        $pid = json_decode($this->send()->body, true)['messages'][0]['id'];
        $this->db->query('UPDATE messages SET subject = ?, detail = ? WHERE public_id = ?', ["caf\xC3", "bo\xEEte", $pid]);
        $res = $this->client->get('/v1/messages/' . $pid, [], $this->auth());
        $this->assertSame(200, $res->status);
        $this->assertStringStartsWith('caf', json_decode($res->body, true)['subject']);
    }

    public function test_a_bounce_reply_that_is_not_utf8_is_stored_as_readable_text(): void
    {
        $pid = json_decode($this->send()->body, true)['messages'][0]['id'];
        (new \App\Mail\Bounce\LogProcessor($this->db, $this->suppress))->process([[
            'type' => 'outcome', 'qid' => 'q1', 'kind' => 'bounced', 'to' => null, 'orig_to' => null, 'dsn' => '5.1.1',
            'reply' => "550 5.1.1 bo\xEEte inconnue", 'relay' => "mx.\xE9.test", 'ts' => gmdate('Y-m-d H:i:s'), 'public_id' => $pid, 'late' => true,
        ]]);
        $stored = $this->db->one('SELECT e.smtp_reply, e.relay, m.detail FROM message_events e JOIN messages m ON m.id = e.message_id WHERE m.public_id = ?', [$pid]);
        foreach ($stored as $column => $text) {
            $this->assertTrue(mb_check_encoding($text, 'UTF-8'), $column);
        }
        $this->assertStringStartsWith('550 5.1.1 bo', $stored['smtp_reply']);
    }
}
