<?php // tests/Controllers/EventsControllerAcsTest.php
namespace App\Tests\Controllers;
use App\Mail\Bounce\LogProcessor;
use App\Mail\Suppressions;
use App\Provider\{ProviderConfig, ProviderStore, SnsVerifier};
use Kip\{App, Database};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** POST /events/acs: the handshake, the shared secret, the caps, and how a report lands. */
final class EventsControllerAcsTest extends TestCase
{
    private const PID = 'msg_000000000000000000000001';
    private const QID = 'op-1';
    private const SECRET = 'topsecret';

    private App $app;
    private Database $db;
    /** @var list<string> */
    private array $fetched = [];

    protected function setUp(): void
    {
        $this->boot();
    }

    private function boot(string $provider = 'acs', ?string $secret = self::SECRET): void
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
        // The send path linked the operation id before handing the message to Azure.
        $this->db->query('INSERT INTO queue_links (queue_id, message_id, created_at) VALUES (?,?,?)', [self::QID, 1, '2026-11-07 08:00:01']);
        $c = $this->app->container;
        $config = new ProviderConfig($provider, null, null, 'kipsend', 'https://kip.communication.azure.com', 'a2V5', $secret);
        $c->instance(ProviderConfig::class, $config);
        $c->instance(LogProcessor::class, new LogProcessor($this->db, new Suppressions($this->db), null, $config->isRelay()));
        $c->instance(SnsVerifier::class, new SnsVerifier(fn() => null));
        $this->fetched = [];
        $c->instance(ProviderStore::class, new ProviderStore($this->db, function (string $u): ?string { $this->fetched[] = $u; return 'ok'; }));
    }

    /** @param array<string,mixed> $data */
    private function reportEvent(string $status, string $qid = self::QID, ?string $ts = null, string $to = 'a@dest.test', array $data = []): array
    {
        return ['id' => bin2hex(random_bytes(8)), 'topic' => 'communicationservices/kipsend',
            'subject' => "sender/hi@example.com/message/$qid",
            'eventType' => 'Microsoft.Communication.EmailDeliveryReportReceived', 'dataVersion' => '1.0', 'metadataVersion' => '1',
            'eventTime' => gmdate('Y-m-d\TH:i:s\Z'),
            'data' => ['sender' => 'hi@example.com', 'recipient' => $to, 'messageId' => $qid, 'status' => $status,
                'deliveryStatusDetails' => ['statusMessage' => $status === 'Bounced' ? '550 5.1.1 user unknown' : '250 ok'],
                'deliveryAttemptTimeStamp' => $ts ?? gmdate('Y-m-d\TH:i:sP')] + $data];
    }

    private function handshake(string $code = 'abc-123'): array
    {
        return [['eventType' => 'Microsoft.EventGrid.SubscriptionValidationEvent', 'data' => ['validationCode' => $code,
            'validationUrl' => 'https://rp-eastus.eventgrid.azure.net:553/x']]];
    }

    private function post(array|string $body, ?string $key = self::SECRET): \Kip\Http\Response
    {
        $headers = $key === null ? [] : ['x-kipsend-events-key' => $key];
        return (new TestClient($this->app))->postJson('/events/acs', $body, $headers);
    }

    /** Event Grid posts the handshake with its own event-type header. */
    private function postHandshake(array $body, ?string $key = null): \Kip\Http\Response
    {
        $headers = ['aeg-event-type' => 'SubscriptionValidation'];
        if ($key !== null) $headers['x-kipsend-events-key'] = $key;
        return (new TestClient($this->app))->postJson('/events/acs', $body, $headers);
    }

    private function rows(string $table): int { return (int) $this->db->one("SELECT COUNT(*) AS n FROM $table")['n']; }
    private function msgStatus(): string { return $this->db->one('SELECT status FROM messages WHERE public_id = ?', [self::PID])['status']; }
    private function note(string $k): ?string { return ($this->app->container->make(ProviderStore::class))->all()[$k]['value'] ?? null; }

    public function testTheHandshakeIsEchoedAndNothingIsFetched(): void
    {
        $res = $this->postHandshake($this->handshake());
        $this->assertSame(200, $res->status);
        $this->assertSame('application/json', $res->headers['Content-Type'] ?? $res->header('Content-Type'));
        $this->assertSame('{"validationResponse":"abc-123"}', $res->body);
        $this->assertSame([], $this->fetched, 'the validation URL must never be fetched');
        $this->assertSame(0, $this->rows('message_events'));
        $this->assertSame([], (new ProviderStore($this->db))->all(), 'the handshake writes nothing');
    }

    public function testAHostileHandshakeCodeIs400(): void
    {
        $this->assertSame(400, $this->postHandshake($this->handshake('abc<script>'))->status);
        $this->assertSame(400, $this->postHandshake($this->handshake(str_repeat('a', 101)))->status);
        $this->assertSame(400, $this->postHandshake($this->handshake("ab\nc"))->status);
    }

    public function testNoKeyWrongKeyAndEmptySecretAllRefuseWithNothingWritten(): void
    {
        foreach ([null, 'wrong'] as $key) {
            $res = $this->post([$this->reportEvent('Delivered')], $key);
            $this->assertSame(403, $res->status);
            $this->assertSame(0, $this->rows('message_events'));
            $this->assertSame([], (new ProviderStore($this->db))->all(), 'an unauthenticated call must not touch provider_status');
            $this->assertSame('accepted', $this->msgStatus());
        }
        $this->boot('acs', '');
        $this->assertSame(403, $this->post([$this->reportEvent('Delivered')])->status);
        $this->assertSame([], (new ProviderStore($this->db))->all());
    }

    public function testADeliveredReportMarksTheMessageAndRecordsTheEventTime(): void
    {
        $res = $this->post([$this->reportEvent('Delivered')]);
        $this->assertSame(200, $res->status);
        $this->assertSame('delivered', $this->msgStatus());
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM message_events WHERE kind = 'sent'")['n']);
        $this->assertNotNull($this->note('last_event_at'));
    }

    /** A report claiming a far-future attempt must not plant that date in stats or row timestamps. */
    public function testAFutureAttemptTimeIsClampedToNow(): void
    {
        $res = $this->post([$this->reportEvent('Delivered', self::QID, '9999-12-31T00:00:00+00:00')]);
        $this->assertSame(200, $res->status);
        $this->assertSame('delivered', $this->msgStatus());
        $now = gmdate('Y-m-d H:i:s');
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM daily_stats WHERE day > ?', [$now])['n']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM messages WHERE updated_at > ?', [$now])['n']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM message_events WHERE event_at > ?', [$now])['n']);
    }

    public function testTheSameReportTwiceLeavesOneRow(): void
    {
        $body = [$this->reportEvent('Delivered')];
        $this->assertSame(200, $this->post($body)->status);
        $this->assertSame(200, $this->post($body)->status);
        $this->assertSame(1, $this->rows('message_events'));
    }

    public function testABouncedReportBouncesAndSuppresses(): void
    {
        $this->assertSame(200, $this->post([$this->reportEvent('Bounced')])->status);
        $this->assertSame('bounced', $this->msgStatus());
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM suppressions WHERE email = 'a@dest.test'")['n']);
    }

    public function testABouncedReportAfterADeliveredOneStillEndsBounced(): void
    {
        $this->post([$this->reportEvent('Delivered')]);
        $this->assertSame(200, $this->post([$this->reportEvent('Bounced')])->status);
        $this->assertSame('bounced', $this->msgStatus());
    }

    public function testAReportForAnUnknownRecentMessageIs503AndAnOldOneIs200(): void
    {
        $recent = $this->post([$this->reportEvent('Delivered', 'unknown-qid')]);
        $this->assertSame(503, $recent->status);
        $this->assertSame(0, $this->rows('message_events'));
        $old = $this->post([$this->reportEvent('Delivered', 'unknown-qid', gmdate('Y-m-d\TH:i:sP', time() - 7200))]);
        $this->assertSame(200, $old->status);
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function testCapsAndShapes(): void
    {
        $this->assertSame(413, $this->post(str_repeat('a', 262145))->status);
        $this->assertSame(400, $this->post('{not json')->status);
        $this->assertSame(400, $this->post(['not' => 'a list'])->status, 'a JSON object is not a list');
        $this->assertSame(400, $this->post(array_fill(0, 101, $this->handshake()[0]))->status);
        $this->assertSame(0, $this->rows('message_events'));
    }

    public function testAnEventOlderThanFourteenDaysIsSkippedWith200(): void
    {
        $res = $this->post([$this->reportEvent('Delivered', self::QID, gmdate('Y-m-d\TH:i:sP', time() - 15 * 86400))]);
        $this->assertSame(200, $res->status);
        $this->assertSame(0, $this->rows('message_events'));
        $this->assertSame('accepted', $this->msgStatus());
    }

    public function testOtherProvidersHaveNoRouteHereAndAcsHasNoRouteOnSes(): void
    {
        $this->boot('postfix');
        $this->assertSame(404, $this->postHandshake($this->handshake())->status);
        $this->boot('ses');
        $this->assertSame(404, $this->postHandshake($this->handshake())->status);
        $this->boot('acs');
        $this->assertSame(404, (new TestClient($this->app))->postJson('/events/ses', $this->handshake())->status);
    }

    public function testTheEventsRateLimitAppliesToTheAcsPath(): void
    {
        // Same pattern as the ses rate-limit test: a low bucket proves the shared 'events' key covers /events/acs.
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views',
            'rate_limit' => ['events' => ['max' => 3, 'window' => 60]]]);
        $db = $app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($db);
        $c = $app->container;
        $c->instance(ProviderConfig::class, new ProviderConfig('acs', null, null, 'kipsend', 'https://kip.communication.azure.com', 'a2V5', self::SECRET));
        $c->instance(LogProcessor::class, new LogProcessor($db, new Suppressions($db), null, true));
        $c->instance(SnsVerifier::class, new SnsVerifier(fn() => null));
        $c->instance(ProviderStore::class, new ProviderStore($db, fn(string $u) => 'ok'));
        $client = new TestClient($app);
        $codes = [];
        for ($i = 0; $i < 4; $i++) $codes[] = $client->postJson('/events/acs', $this->handshake(), ['aeg-event-type' => 'SubscriptionValidation'])->status;
        $this->assertSame([200, 200, 200, 429], $codes);
    }
}
