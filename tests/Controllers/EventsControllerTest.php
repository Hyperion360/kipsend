<?php // tests/Controllers/EventsControllerTest.php
namespace App\Tests\Controllers;
use App\Mail\Bounce\LogProcessor;
use App\Mail\Suppressions;
use App\Provider\{ProviderConfig, ProviderStore, SnsVerifier};
use Kip\{App, Database};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class EventsControllerTest extends TestCase
{
    private const CERT_URL = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem';
    private const TOPIC = 'arn:aws:sns:us-east-1:123456789012:kipsend-events';
    private const PID = 'msg_000000000000000000000001';

    private App $app;
    private Database $db;
    private $key;
    private string $certPem;
    /** @var list<string> */
    private array $fetched = [];
    private ?array $certFetched = null;
    private ?string $fetchResult = 'ok';

    protected function setUp(): void
    {
        $cfg = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $this->key = openssl_pkey_new($cfg);
        $csr = openssl_csr_new(['commonName' => 'sns.test'], $this->key, $cfg);
        openssl_x509_export(openssl_csr_sign($csr, null, $this->key, 1, $cfg), $pem);
        $this->certPem = $pem;
        $this->boot('ses');
    }

    private function boot(string $provider): void
    {
        $this->app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        $this->db = $this->app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->db->query(
            'INSERT INTO messages (public_id, domain_id, message_id, from_email, to_email, subject, status, size, created_at, updated_at)
             VALUES (?,1,?,?,?,?,?,100,?,?)',
            [self::PID, self::PID . '@example.com', 'hi@example.com', 'a@dest.test', 's', 'accepted', '2026-11-07 08:00:00', '2026-11-07 08:00:00']
        );
        $c = $this->app->container;
        $config = new ProviderConfig($provider, self::TOPIC, 'us-east-1');
        $c->instance(ProviderConfig::class, $config);
        $c->instance(LogProcessor::class, new LogProcessor($this->db, new Suppressions($this->db), null, $config->isRelay()));
        $c->instance(SnsVerifier::class, new SnsVerifier(function (string $u): string { $this->certFetched[] = $u; return $this->certPem; }));
        $this->fetched = [];
        $c->instance(ProviderStore::class, new ProviderStore($this->db, function (string $u): ?string { $this->fetched[] = $u; return $this->fetchResult; }));
    }

    /** @param array<string,mixed> $m */
    private function sign(array $m, ?int $algo = null): array
    {
        $fields = $m['Type'] === 'Notification'
            ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        $s = '';
        foreach ($fields as $f) if (isset($m[$f])) $s .= $f . "\n" . $m[$f] . "\n";
        openssl_sign($s, $sig, $this->key, OPENSSL_ALGO_SHA1);
        return $m + ['SignatureVersion' => '1', 'Signature' => base64_encode($sig), 'SigningCertURL' => self::CERT_URL];
    }

    /** @param array<string,mixed> $event */
    private function notification(array $event, ?string $ts = null, string $topic = self::TOPIC, ?string $rawMessage = null): array
    {
        return $this->sign(['Type' => 'Notification', 'MessageId' => bin2hex(random_bytes(4)), 'TopicArn' => $topic,
            'Message' => $rawMessage ?? json_encode($event), 'Timestamp' => $ts ?? gmdate('Y-m-d\TH:i:s.000\Z')]);
    }

    /** An SES event the way the docs show it: our id lives only in the X-Kipsend-Id header. */
    private function ses(string $type, array $detail): array
    {
        return ['eventType' => $type, 'mail' => [
            'timestamp' => '2026-11-14T10:00:00.000Z', 'messageId' => '0100018c-ses-style-id-000000',
            'headers' => [['name' => 'From', 'value' => 'hi@example.com'], ['name' => 'X-Kipsend-Id', 'value' => self::PID]],
            'commonHeaders' => ['messageId' => '<0100018c-other-id@email.amazonses.com>'],
        ]] + $detail;
    }

    private function delivery(): array
    {
        return $this->ses('Delivery', ['delivery' => ['timestamp' => '2026-11-14T10:00:05.000Z', 'recipients' => ['a@dest.test'], 'smtpResponse' => '250 ok']]);
    }

    private function bounce(): array
    {
        return $this->ses('Bounce', ['bounce' => ['bounceType' => 'Permanent', 'timestamp' => '2026-11-14T10:05:00.000Z',
            'bouncedRecipients' => [['emailAddress' => 'a@dest.test', 'status' => '5.1.1', 'diagnosticCode' => 'smtp; 550 5.1.1 unknown']]]]);
    }

    private function post(array|string $body): \Kip\Http\Response
    {
        return (new TestClient($this->app))->postJson('/events/ses', $body);
    }

    private function rows(string $table): int { return (int) $this->db->one("SELECT COUNT(*) AS n FROM $table")['n']; }
    private function msgStatus(): string { return $this->db->one('SELECT status FROM messages WHERE public_id = ?', [self::PID])['status']; }
    private function note(string $k): ?string { return ($this->app->container->make(ProviderStore::class))->all()[$k]['value'] ?? null; }

    public function test_a_valid_delivery_marks_the_message_delivered_once(): void
    {
        $body = $this->notification($this->delivery());
        $this->assertSame(200, $this->post($body)->status);
        $this->assertSame('delivered', $this->msgStatus());
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM message_events WHERE kind = 'sent'")['n']);
        $this->assertNotNull($this->note('last_event_at'));
        $this->assertSame(200, $this->post($body)->status); // SNS retry
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM message_events WHERE kind = 'sent'")['n']);
    }

    public function test_postfix_mode_has_no_such_route_and_writes_nothing(): void
    {
        $this->boot('postfix');
        $res = $this->post($this->notification($this->delivery()));
        $this->assertSame(404, $res->status);
        $this->assertSame(0, $this->rows('message_events'));
        $this->assertSame('accepted', $this->msgStatus());
        $this->assertNull($this->certFetched);
    }

    public function test_default_postfix_config_leaves_other_routes_alone(): void
    {
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        // What public/index.php registers; ProviderConfig is left to the container, so it is the postfix default.
        $db = $app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($db);
        $app->container->instance(SnsVerifier::class, new SnsVerifier(fn() => null));
        $app->container->instance(LogProcessor::class, new LogProcessor($db, new Suppressions($db)));
        $client = new TestClient($app);
        $this->assertSame(404, $client->postJson('/events/ses', '{}')->status);
        $this->assertNotSame(404, $client->get('/')->status);
    }

    public function test_a_forged_signature_is_403_with_no_detail_and_nothing_written(): void
    {
        $m = $this->notification($this->delivery());
        $m['Signature'] = base64_encode('forged');
        $res = $this->post($m);
        $this->assertSame(403, $res->status);
        $this->assertSame('Forbidden', $res->body);
        $this->assertSame(0, $this->rows('message_events'));
        $this->assertSame([], (new ProviderStore($this->db))->all(), 'an unauthenticated refusal must not touch provider_status');
    }

    public function test_a_tampered_message_is_403(): void
    {
        $m = $this->notification($this->delivery());
        $m['Message'] = str_replace('Delivery', 'Bounce', $m['Message']);
        $this->assertSame(403, $this->post($m)->status);
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_a_valid_signature_from_another_topic_is_403(): void
    {
        $res = $this->post($this->notification($this->delivery(), null, 'arn:aws:sns:us-east-1:999:other'));
        $this->assertSame(403, $res->status);
        $this->assertSame('Forbidden', $res->body);
        $this->assertStringContainsString('different SNS topic', (string) $this->note('last_error'));
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_a_hostile_cert_url_is_403_and_never_fetched(): void
    {
        $m = $this->notification($this->delivery());
        $m['SigningCertURL'] = 'https://evil.test/cert.pem';
        $this->assertSame(403, $this->post($m)->status);
        $this->assertNull($this->certFetched);
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_an_oversize_body_is_413(): void
    {
        $this->assertSame(413, $this->post(str_repeat('a', 262145))->status);
        $this->assertNull($this->certFetched);
    }

    public function test_invalid_json_is_400(): void
    {
        $this->assertSame(400, $this->post('{not json')->status);
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function test_only_the_start_of_an_oversized_timestamp_is_read(): void
    {
        // Reading a date is slow on a long run of signs, and this one is read before the signature is checked.
        $ts = gmdate('Y-m-d\TH:i:s.000\Z') . str_repeat(' ', 300) . str_repeat('+', 250_000);
        $this->assertSame(200, $this->post($this->notification($this->delivery(), $ts))->status);
        $this->assertSame(1, $this->rows('message_events'));
    }

    public function test_a_genuine_message_older_than_14_days_is_refused(): void
    {
        $old = $this->post($this->notification($this->delivery(), gmdate('Y-m-d\TH:i:s.000\Z', time() - 15 * 86400)));
        $this->assertSame(403, $old->status);
        $this->assertSame('Forbidden', $old->body);
        $this->assertSame([], (new ProviderStore($this->db))->all());
        $this->assertSame(0, $this->rows('message_events'));
        $this->assertSame(200, $this->post($this->notification($this->delivery(), gmdate('Y-m-d\TH:i:s.000\Z', time() - 13 * 86400)))->status);
        $this->assertSame(1, $this->rows('message_events'));
    }

    public function test_a_bounce_after_a_delivery_ends_bounced_and_suppresses_the_address(): void
    {
        $this->post($this->notification($this->delivery()));
        $this->assertSame(200, $this->post($this->notification($this->bounce()))->status);
        $this->assertSame('bounced', $this->msgStatus());
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM suppressions WHERE email = 'a@dest.test'")['n']);
    }

    public function test_a_trusted_subscription_confirmation_is_fetched_once(): void
    {
        $url = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=abc';
        $m = $this->sign(['Type' => 'SubscriptionConfirmation', 'MessageId' => 'm1', 'TopicArn' => self::TOPIC, 'Message' => 'You have chosen to subscribe',
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'), 'SubscribeURL' => $url, 'Token' => 'abc']);
        $this->assertSame(200, $this->post($m)->status);
        $this->assertSame([$url], $this->fetched);
        $this->assertSame('confirmed', $this->note('subscription'));
    }

    public function test_an_untrusted_subscribe_url_is_not_fetched(): void
    {
        $m = $this->sign(['Type' => 'SubscriptionConfirmation', 'MessageId' => 'm1', 'TopicArn' => self::TOPIC, 'Message' => 'x',
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'), 'SubscribeURL' => 'https://evil.test/?Token=abc', 'Token' => 'abc']);
        $this->assertSame(200, $this->post($m)->status);
        $this->assertSame([], $this->fetched);
        $this->assertStringContainsString('not an Amazon SNS', (string) $this->note('last_error'));
    }

    public function test_a_notification_whose_message_is_not_json_is_200_and_writes_nothing(): void
    {
        $this->assertSame(200, $this->post($this->notification([], null, self::TOPIC, 'plain text'))->status);
        $this->assertSame(0, $this->rows('message_events'));
        $this->assertNotNull($this->note('last_error'));
    }

    public function test_a_missing_timestamp_is_403_and_writes_nothing(): void
    {
        $m = $this->notification($this->delivery());
        unset($m['Timestamp']);
        $res = $this->post($m);
        $this->assertSame(403, $res->status);
        $this->assertSame('Forbidden', $res->body);
        $this->assertSame([], (new ProviderStore($this->db))->all());
    }

    public function test_unsubscribe_confirmation_is_200_and_an_unknown_type_403_with_no_writes_or_fetch(): void
    {
        // An unknown Type has no signed-field list, so the verifier refuses it before the type switch.
        foreach (['UnsubscribeConfirmation' => 200, 'SomethingNew' => 403] as $type => $want) {
            $m = $this->sign(['Type' => $type, 'MessageId' => 'm1', 'TopicArn' => self::TOPIC, 'Message' => 'x',
                'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'), 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?a=b', 'Token' => 't']);
            $this->assertSame($want, $this->post($m)->status, $type);
        }
        $this->assertSame([], $this->fetched);
        $this->assertSame(0, $this->rows('message_events'));
        $this->assertSame([], (new ProviderStore($this->db))->all());
    }

    public function test_an_event_for_an_unknown_public_id_is_ignored(): void
    {
        $e = $this->delivery();
        $e['mail']['headers'][1]['value'] = 'msg_000000000000000000000999';
        $this->assertSame(200, $this->post($this->notification($e))->status);
        $this->assertSame(0, $this->rows('message_events'));
        $this->assertSame('accepted', $this->msgStatus());
    }

    public function test_a_badly_signed_subscription_confirmation_fetches_nothing(): void
    {
        $m = $this->sign(['Type' => 'SubscriptionConfirmation', 'MessageId' => 'm1', 'TopicArn' => self::TOPIC, 'Message' => 'x',
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'), 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Token=abc', 'Token' => 'abc']);
        $m['Signature'] = base64_encode('forged');
        $this->assertSame(403, $this->post($m)->status);
        $this->assertSame([], $this->fetched);
        $this->assertSame([], (new ProviderStore($this->db))->all());
    }

    public function test_a_failed_confirmation_fetch_is_recorded(): void
    {
        $this->fetchResult = null;
        $m = $this->sign(['Type' => 'SubscriptionConfirmation', 'MessageId' => 'm1', 'TopicArn' => self::TOPIC, 'Message' => 'x',
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'), 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Token=abc', 'Token' => 'abc']);
        $this->assertSame(200, $this->post($m)->status);
        $this->assertSame('confirm_failed', $this->note('subscription'));
    }

    public function test_a_signed_complaint_suppresses_the_address_and_marks_the_message(): void
    {
        $e = $this->ses('Complaint', ['complaint' => ['complaintFeedbackType' => 'abuse', 'timestamp' => '2026-11-14T10:02:00.000Z',
            'complainedRecipients' => [['emailAddress' => 'a@dest.test']]]]);
        $this->assertSame(200, $this->post($this->notification($e))->status);
        $this->assertSame('complaint', $this->db->one("SELECT reason FROM suppressions WHERE email = 'a@dest.test'")['reason']);
        $this->assertSame('complaint', $this->db->one('SELECT detail FROM messages WHERE public_id = ?', [self::PID])['detail']);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM webhook_events WHERE event = 'message.complained'")['n']);
    }

    public function test_the_events_rate_limit_key_applies_to_the_events_ses_path(): void
    {
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views',
            'rate_limit' => ['events' => ['max' => 3, 'window' => 60]]]);
        $db = $app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($db);
        $app->container->instance(SnsVerifier::class, new SnsVerifier(fn() => null));
        $app->container->instance(LogProcessor::class, new LogProcessor($db, new Suppressions($db)));
        $client = new TestClient($app);
        $codes = [];
        for ($i = 0; $i < 4; $i++) $codes[] = $client->postJson('/events/ses', '{}')->status;
        $this->assertSame([404, 404, 404, 429], $codes);
    }
}
