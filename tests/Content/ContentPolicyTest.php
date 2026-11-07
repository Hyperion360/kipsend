<?php // tests/Content/ContentPolicyTest.php
namespace App\Tests\Content;
use App\Mail\{ApiKeys, RecipientDomains, Sendmail, SendService, Suppressions};
use App\Mail\Content\{ContentScore, ContentScorer};
use Kip\{App, Database};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The per-key policy end to end through POST /v1/send, with a scripted scorer. */
final class ContentPolicyTest extends TestCase
{
    private TestClient $client;
    private Database $db;
    private string $spool;
    private ?ContentScore $result;
    private ?\Throwable $boom = null;
    private int $calls = 0;
    /** @var array{0:string,1:?string,2:?string} */
    private array $lastArgs = ['', null, null];
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->spool = sys_get_temp_dir() . '/kipsend-cp-' . bin2hex(random_bytes(4));
        mkdir($this->spool);
        putenv('KIPSEND_SPOOL=' . $this->spool);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        $this->db = $app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $sendmail = new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail');
        $recipients = new RecipientDomains($this->db, fn (string $d, string $t): ?array => $t === 'MX' ? ['mx.' . $d] : []);
        $self = $this;
        $scorer = new class($self) implements ContentScorer {
            public function __construct(private ContentPolicyTest $t) {}
            public function score(string $subject, ?string $text, ?string $html): ?ContentScore { return $this->t->scoreCall($subject, $text, $html); }
        };
        $app->container->instance(SendService::class, new SendService(
            $this->db, new Suppressions($this->db), $sendmail, $recipients, 5, null, null, $scorer, function (string $m): void { $this->warnings[] = $m; }
        ));
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->client = new TestClient($app);
        $this->result = new ContentScore(30, 'Poor', ['urgency' => 2, 'money' => 1], ['zip zap', 'free cash']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool . '/*') ?: [] as $f) unlink($f);
        rmdir($this->spool);
        putenv('KIPSEND_SPOOL');
    }

    /** @internal called by the scripted scorer */
    public function scoreCall(string $subject, ?string $text, ?string $html): ?ContentScore
    {
        $this->calls++;
        $this->lastArgs = [$subject, $text, $html];
        if ($this->boom !== null) throw $this->boom;
        return $this->result;
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function send(string $key, array $over = []): array
    {
        $r = $this->client->postJson('/v1/send', $over + ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'Hello', 'text' => 'Body'], ['authorization' => 'Bearer ' . $key]);
        return [$r->status, json_decode($r->body, true)];
    }

    private function key(string $policy, int $min = 40): string
    {
        return (new ApiKeys($this->db))->create('k' . $policy, null, 100, $policy, $min);
    }

    public function test_a_new_key_defaults_to_off_with_a_minimum_of_forty(): void
    {
        $this->key('off');
        $row = $this->db->one('SELECT spam_policy, spam_min_score FROM api_keys');
        $this->assertSame(['off', 40], [$row['spam_policy'], (int) $row['spam_min_score']]);
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, created_at) VALUES ('raw','p','h','2026-01-01 00:00:00')");
        $this->assertSame('off', $this->db->one("SELECT spam_policy FROM api_keys WHERE name = 'raw'")['spam_policy'], 'the column default');
    }

    public function test_off_sends_stores_the_score_and_says_nothing_in_the_response(): void
    {
        [$status, $body] = $this->send($this->key('off'));
        $this->assertSame(202, $status);
        $this->assertArrayNotHasKey('content', $body);
        $this->assertArrayNotHasKey('warnings', $body);
        $row = $this->db->one('SELECT spam_score, spam_rating, spam_categories FROM messages');
        $this->assertSame([30, 'Poor', '{"urgency":2,"money":1}'], [(int) $row['spam_score'], $row['spam_rating'], $row['spam_categories']]);
    }

    public function test_warn_reports_the_score_and_a_warning_when_poor(): void
    {
        [$status, $body] = $this->send($this->key('warn'));
        $this->assertSame(202, $status);
        $this->assertSame(30, $body['content']['score']);
        $this->assertSame('Poor', $body['content']['rating']);
        $this->assertSame(['urgency' => 2, 'money' => 1], $body['content']['categories']);
        $this->assertSame(['zip zap', 'free cash'], $body['content']['flagged']);
        $this->assertSame('content_poor', $body['warnings'][0]['code']);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) AS n FROM messages')['n']);
    }

    public function test_warn_with_a_good_score_has_content_but_no_warning(): void
    {
        $this->result = new ContentScore(95, 'Great');
        [, $body] = $this->send($this->key('warn'));
        $this->assertSame(95, $body['content']['score']);
        $this->assertArrayNotHasKey('warnings', $body);
    }

    public function test_block_refuses_a_low_score_with_the_flagged_wording_and_records_nothing(): void
    {
        [$status, $body] = $this->send($this->key('block', 40), ['to' => ['a@dest.test', 'b@dest.test']]);
        $this->assertSame(422, $status);
        $this->assertSame('content_flagged', $body['error']['code']);
        $this->assertSame(30, $body['error']['details']['score']);
        $this->assertSame(40, $body['error']['details']['min_score']);
        $this->assertSame(['zip zap', 'free cash'], $body['error']['details']['flagged']);
        $this->assertSame(['urgency' => 2, 'money' => 1], $body['error']['details']['categories']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM messages')['n']);
        $this->assertSame([], glob($this->spool . '/*.eml'));
    }

    public function test_block_lets_a_score_at_the_minimum_through(): void
    {
        [$status, $body] = $this->send($this->key('block', 30));
        $this->assertSame(202, $status);
        $this->assertSame('Poor', $body['content']['rating']);
    }

    public function test_a_message_is_scored_once_however_many_recipients(): void
    {
        [$status] = $this->send($this->key('warn'), ['to' => ['a@dest.test', 'b@dest.test', 'c@dest.test']]);
        $this->assertSame(202, $status);
        $this->assertSame(1, $this->calls);
        $this->assertSame(3, (int) $this->db->one('SELECT COUNT(*) AS n FROM messages WHERE spam_score = 30')['n']);
    }

    public function test_a_failing_scorer_never_blocks_a_send_even_under_block(): void
    {
        $this->boom = new \RuntimeException('secret wording: zip zap');
        [$status, $body] = $this->send($this->key('block', 100));
        $this->assertSame(202, $status);
        $this->assertArrayNotHasKey('content', $body);
        $this->assertNull($this->db->one('SELECT spam_score FROM messages')['spam_score']);
        $this->assertCount(1, $this->warnings);
        $this->assertStringNotContainsString('zip zap', $this->warnings[0], 'the log never quotes the scored text');
    }

    public function test_a_scorer_with_no_opinion_sends_unscored(): void
    {
        $this->result = null;
        [$status, $body] = $this->send($this->key('block', 100));
        $this->assertSame(202, $status);
        $this->assertArrayNotHasKey('content', $body);
    }

    public function test_validation_errors_come_before_scoring(): void
    {
        $this->send($this->key('block'), ['subject' => '']);
        $this->assertSame(0, $this->calls);
    }

    public function test_a_message_with_only_html_hands_the_scorer_its_html(): void
    {
        $this->result = new ContentScore(90, 'Great');
        $this->send($this->key('warn'), ['subject' => 'Hello', 'text' => null, 'html' => '<p>Hi</p>']);
        $this->assertSame(['Hello', null, '<p>Hi</p>'], $this->lastArgs);
    }
}
