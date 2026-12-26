<?php // tests/Mail/SendServiceEdgeCasesTest.php
namespace App\Tests\Mail;

use App\Mail\Content\{ContentScore, ContentScorer};
use App\Mail\{ApiError, ApiKeys, RecipientDomains, SendService, Sendmail, Suppressions, UnsubscribeTokens};
use App\Ops\Settings;
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

/** Limits, ordering of refusals, input shapes and partial failures of the send path, against a real in-memory database. */
final class SendServiceEdgeCasesTest extends TestCase
{
    private Database $db;
    private string $spool;
    /** @var array<string, list<string>|null> domain => MX answer; a missing domain has a normal MX */
    private array $mx = [];
    private Suppressions $suppressions;
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->spool = sys_get_temp_dir() . '/kipsend-sse-' . bin2hex(random_bytes(4));
        mkdir($this->spool);
        putenv('KIPSEND_SPOOL=' . $this->spool);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => $root . '/app/views']);
        $this->db = $app->container->make(Database::class);
        foreach (glob($root . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->suppressions = new Suppressions($this->db);
        // The shipped warm-up default (50 a day) is not what these tests are about.
        (new Settings($this->db))->set('warmup_cap', 'off');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->spool . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->spool);
        putenv('KIPSEND_SPOOL');
    }

    private function service(?string $sendmailBinary = null, int $hourlyCap = 5, ?object $scorer = null, ?UnsubscribeTokens $tokens = null): SendService
    {
        $dns = new RecipientDomains($this->db, fn(string $d, string $t): ?array => array_key_exists($d, $this->mx) ? ($t === 'MX' ? $this->mx[$d] : []) : ($t === 'MX' ? ['mx.' . $d] : []));
        return new SendService(
            $this->db, $this->suppressions, new Sendmail($sendmailBinary ?? dirname(__DIR__, 2) . '/bin/fake-sendmail'), $dns,
            $hourlyCap, $tokens, null, $scorer, function (string $m): void { $this->warnings[] = $m; },
        );
    }

    /** @return array<string,mixed> */
    private function key(int $limit = 100, ?int $domainId = null, array $extra = []): array
    {
        static $n = 0;
        $n++;
        (new ApiKeys($this->db))->create("k$n", $domainId, $limit);
        $id = (int) $this->db->lastInsertId();
        foreach ($extra as $col => $v) $this->db->query("UPDATE api_keys SET $col = ? WHERE id = ?", [$v, $id]);
        return $this->db->one('SELECT * FROM api_keys WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed> */
    private function mail(array $over = []): array
    {
        return $over + ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'Hello', 'text' => 'Hi'];
    }

    private function refusal(callable $do): ApiError
    {
        try {
            $do();
        } catch (ApiError $e) {
            return $e;
        }
        $this->fail('Expected the send to be refused.');
    }

    private function rows(): int { return (int) $this->db->one('SELECT COUNT(*) n FROM messages')['n']; }

    /** Inserts $n rows for the key at the given time. */
    private function fill(int $keyId, int $n, string $createdAt, string $status = 'delivered', ?string $detail = null, string $to = 'old@dest.test'): void
    {
        static $seq = 0;
        for ($i = 0; $i < $n; $i++) {
            $seq++;
            $pid = sprintf('msg_f%023d', $seq);
            $this->db->query(
                'INSERT INTO messages (public_id, domain_id, api_key_id, message_id, from_email, to_email, subject, status, detail, size, created_at, updated_at)
                 VALUES (?,1,?,?,?,?,?,?,?,10,?,?)',
                [$pid, $keyId, "$pid@example.com", 'hi@example.com', $to, 's', $status, $detail, $createdAt, $createdAt]
            );
        }
    }

    private function today(string $time = '00:00:00'): string { return gmdate('Y-m-d') . ' ' . $time; }

    // ---- who may send, and as whom ----

    public function test_a_domain_that_is_neither_pending_nor_active_is_reported_as_unknown(): void
    {
        $this->db->query("UPDATE domains SET status = 'disabled'");
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail()));
        $this->assertSame([422, 'unknown_domain'], [$e->status, $e->errorCode]);
        $this->assertSame(0, $this->rows());
    }

    public function test_a_pending_domain_gets_its_own_error_code(): void
    {
        $this->db->query("UPDATE domains SET status = 'pending'");
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail()));
        $this->assertSame('domain_not_verified', $e->errorCode);
    }

    public function test_a_key_scoped_to_another_domain_is_refused_but_its_own_domain_works(): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('other.com','bounces.other.com','active','2026-01-01 00:00:00')");
        $scopedToOther = $this->key(100, 2);
        $e = $this->refusal(fn() => $this->service()->send($scopedToOther, $this->mail()));
        $this->assertSame([403, 'domain_not_allowed'], [$e->status, $e->errorCode]);
        $this->assertSame(0, $this->rows());

        $out = $this->service()->send($scopedToOther, $this->mail(['from' => 'x@other.com']));
        $this->assertSame('queued', $out['messages'][0]['status']);
    }

    public function test_the_from_domain_is_matched_case_insensitively_and_stored_lowercase(): void
    {
        $this->service()->send($this->key(), $this->mail(['from' => 'Hi@EXAMPLE.com']));
        $this->assertSame('hi@example.com', $this->db->one('SELECT from_email FROM messages')['from_email']);
    }

    public function test_a_paused_domain_beats_a_paused_key_and_names_the_reason(): void
    {
        $this->db->query("UPDATE domains SET paused_at = '2026-11-07 10:00:00', paused_reason = 'bounce rate'");
        $key = $this->key(100, null, ['paused_at' => '2026-11-07 10:00:00', 'paused_reason' => 'key reason']);
        $e = $this->refusal(fn() => $this->service()->send($key, $this->mail()));
        $this->assertSame([503, 'sending_paused'], [$e->status, $e->errorCode]);
        $this->assertStringContainsString('bounce rate', $e->getMessage());
        $this->assertStringNotContainsString('key reason', $e->getMessage());
    }

    public function test_a_paused_key_without_a_reason_still_gets_a_readable_message(): void
    {
        $key = $this->key(100, null, ['paused_at' => '2026-11-07 10:00:00']);
        $e = $this->refusal(fn() => $this->service()->send($key, $this->mail()));
        $this->assertStringContainsString('an operator paused it', $e->getMessage());
    }

    /** @return array<string, array{mixed}> */
    public static function badFroms(): array
    {
        return [
            'null' => [null],
            'a number' => [42],
            'array without email' => [['name' => 'No Address']],
            'array with a non-string email' => [['email' => ['a@b.test']]],
            'array with a non-string name' => [['email' => 'hi@example.com', 'name' => ['x']]],
            'angle brackets around junk' => ['Name <not-an-email>'],
            'quoted local part' => ['"a b"@example.com'],
            'ip literal domain' => ['a@[192.0.2.1]'],
            'an address over 254 characters' => [str_repeat('a', 250) . '@example.com'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badFroms')]
    public function test_a_malformed_from_is_refused_before_anything_is_recorded(mixed $from): void
    {
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['from' => $from])));
        $this->assertSame('invalid_from', $e->errorCode);
        $this->assertSame(0, $this->rows());
    }

    public function test_the_sender_name_can_come_as_an_array_or_as_a_quoted_display_name(): void
    {
        $svc = $this->service();
        $svc->send($this->key(), $this->mail(['from' => ['email' => 'hi@example.com', 'name' => 'Ada Lovelace'], 'to' => 'one@dest.test']));
        $svc->send($this->key(), $this->mail(['from' => '  "Grace Hopper"  <hi@example.com>  ', 'to' => 'two@dest.test']));
        $raws = array_column($this->db->all('SELECT raw_message FROM messages ORDER BY id'), 'raw_message');
        $this->assertStringContainsString('Ada Lovelace', $raws[0]);
        $this->assertStringContainsString('Grace Hopper', $raws[1]);
        $this->assertStringNotContainsString('"Grace Hopper"  <', $raws[1]);
    }

    // ---- recipients ----

    public function test_recipients_that_differ_only_by_case_are_one_recipient(): void
    {
        $out = $this->service()->send($this->key(), $this->mail(['to' => ['A@Dest.test', 'a@dest.TEST', 'b@dest.test']]));
        $this->assertSame(['a@dest.test', 'b@dest.test'], array_column($out['messages'], 'to'));
        $this->assertSame(2, $this->rows());
    }

    public function test_every_message_gets_its_own_msg_id_of_24_hex_characters(): void
    {
        $out = $this->service()->send($this->key(), $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $ids = array_column($out['messages'], 'id');
        foreach ($ids as $id) $this->assertMatchesRegularExpression('/^msg_[0-9a-f]{24}$/D', $id);
        $this->assertCount(2, array_unique($ids));
    }

    public function test_fifty_recipients_is_the_limit_and_fifty_one_is_refused(): void
    {
        $list = fn(int $n) => array_map(fn($i) => "u$i@dest.test", range(1, $n));
        $e = $this->refusal(fn() => $this->service()->send($this->key(1000), $this->mail(['to' => $list(51)])));
        $this->assertSame('too_many_recipients', $e->errorCode);
        $this->assertSame(0, $this->rows());

        $out = $this->service(hourlyCap: 99)->send($this->key(1000), $this->mail(['to' => $list(50)]));
        $this->assertCount(50, $out['messages']);
    }

    /** @return array<string, array{mixed}> */
    public static function badRecipients(): array
    {
        return [
            'empty list' => [[]],
            'null' => [null],
            'a number' => [7],
            'empty string' => [''],
            'a nested list' => [[['a@dest.test']]],
            'one bad among good' => [['a@dest.test', 'nope']],
            'a null among good' => [['a@dest.test', null]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badRecipients')]
    public function test_a_malformed_recipient_list_refuses_the_whole_request(mixed $to): void
    {
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['to' => $to])));
        $this->assertSame('invalid_to', $e->errorCode);
        $this->assertSame(0, $this->rows());
    }

    // ---- subject, body, headers, flags ----

    public function test_the_subject_may_be_900_bytes_but_not_901_or_blank(): void
    {
        $this->service()->send($this->key(), $this->mail(['subject' => str_repeat('s', 900)]));
        $this->assertSame(255, strlen($this->db->one('SELECT subject FROM messages')['subject']), 'the stored subject is cut to 255');
        foreach ([str_repeat('s', 901), '', "  \t ", 5, null] as $bad) {
            $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['subject' => $bad, 'to' => 'z@dest.test'])));
            $this->assertSame('invalid_subject', $e->errorCode);
        }
    }

    public function test_empty_strings_count_as_missing_bodies_and_non_strings_are_refused_by_name(): void
    {
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['text' => '', 'html' => ''])));
        $this->assertSame('missing_body', $e->errorCode);
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['text' => ['x']])));
        $this->assertSame('invalid_text', $e->errorCode);
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['text' => null, 'html' => 12])));
        $this->assertSame('invalid_html', $e->errorCode);
        // Either body alone is enough.
        $out = $this->service()->send($this->key(), $this->mail(['text' => '', 'html' => '<p>x</p>']));
        $this->assertSame('queued', $out['messages'][0]['status']);
    }

    public function test_reply_to_headers_and_unsubscribe_flag_are_validated(): void
    {
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['reply_to' => 'not an address'])));
        $this->assertSame('invalid_reply_to', $e->errorCode);
        foreach ([['headers' => 'x'], ['headers' => ['X-A' => 1]], ['headers' => ['plain']]] as $bad) {
            $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail($bad)));
            $this->assertSame('invalid_headers', $e->errorCode);
        }
        foreach (['true', 1, 'yes', 0, []] as $flag) {
            $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['unsubscribe' => $flag])));
            $this->assertSame('invalid_unsubscribe', $e->errorCode);
        }
        $this->assertSame(0, $this->rows());
    }

    public function test_unsubscribe_without_a_secret_is_refused_before_any_row_is_written(): void
    {
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['unsubscribe' => true, 'to' => ['a@dest.test', 'b@dest.test']])));
        $this->assertSame([500, 'unsubscribe_unavailable'], [$e->status, $e->errorCode]);
        $this->assertSame(0, $this->rows());

        $e = $this->refusal(fn() => $this->service(tokens: new UnsubscribeTokens(''))->send($this->key(), $this->mail(['unsubscribe' => true])));
        $this->assertSame('unsubscribe_unavailable', $e->errorCode, 'an empty secret is not a secret');
    }

    public function test_an_unsubscribe_link_is_unique_per_message_and_verifies_back_to_it(): void
    {
        $tokens = new UnsubscribeTokens('s3cret', 'https://send.example.com/');
        $out = $this->service(tokens: $tokens)->send($this->key(), $this->mail(['unsubscribe' => true, 'to' => ['a@dest.test', 'b@dest.test']]));
        $raws = array_column($this->db->all('SELECT public_id, raw_message FROM messages ORDER BY id'), 'raw_message', 'public_id');
        $this->assertCount(2, $raws);
        $seen = [];
        foreach ($raws as $pid => $raw) {
            $this->assertSame(1, preg_match('#https://send\.example\.com/u/([a-z2-7]{45})#', $raw, $m), 'the link has no double slash');
            $this->assertSame($pid, $tokens->verify($m[1]));
            $seen[$m[1]] = true;
        }
        $this->assertCount(2, $seen);
        $this->assertSame(array_keys($raws), array_column($out['messages'], 'id'));
    }

    // ---- daily limit, row ceiling, warm-up cap, hourly cap ----

    public function test_the_daily_limit_allows_exactly_the_limit_and_refuses_one_more(): void
    {
        $key = $this->key(3);
        $svc = $this->service(hourlyCap: 99);
        $svc->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $svc->send($key, $this->mail(['to' => 'c@dest.test']));
        $this->assertSame(3, $this->rows());
        $e = $this->refusal(fn() => $svc->send($key, $this->mail(['to' => 'd@dest.test'])));
        $this->assertSame([429, 'daily_limit'], [$e->status, $e->errorCode]);
        $this->assertSame(3, $this->rows());
    }

    public function test_a_batch_that_would_cross_the_limit_is_refused_whole_not_trimmed(): void
    {
        $key = $this->key(3);
        $e = $this->refusal(fn() => $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test', 'c@dest.test', 'd@dest.test']])));
        $this->assertSame('daily_limit', $e->errorCode);
        $this->assertSame(0, $this->rows());
    }

    public function test_only_todays_rows_count_so_yesterday_just_before_midnight_is_forgotten(): void
    {
        $key = $this->key(2);
        $this->fill($key['id'], 2, gmdate('Y-m-d 23:59:59', time() - 86400));
        $out = $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $this->assertCount(2, $out['messages']);
        // And a row stamped at exactly 00:00:00 today does count.
        $other = $this->key(1);
        $this->fill($other['id'], 1, $this->today('00:00:00'));
        $e = $this->refusal(fn() => $this->service()->send($other, $this->mail(['to' => 'z@dest.test'])));
        $this->assertSame('daily_limit', $e->errorCode);
    }

    public function test_suppressed_and_bad_domain_rows_are_free_under_the_daily_limit_but_other_failures_are_not(): void
    {
        $key = $this->key(2);
        $this->fill($key['id'], 5, $this->today('01:00:00'), 'suppressed', 'hard_bounce');
        $this->fill($key['id'], 5, $this->today('01:00:00'), 'failed', 'recipient_domain_invalid');
        $out = $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $this->assertCount(2, $out['messages'], 'ten free rows leave the whole limit open');

        $this->fill($key['id'], 1, $this->today('01:00:00'), 'failed', 'sendmail exited 75');
        $e = $this->refusal(fn() => $this->service()->send($key, $this->mail(['to' => 'c@dest.test'])));
        $this->assertSame('daily_limit', $e->errorCode, 'a failed delivery attempt still used the quota');
    }

    public function test_a_full_key_may_still_submit_a_request_where_every_address_is_suppressed(): void
    {
        $key = $this->key(1);
        $this->fill($key['id'], 1, $this->today('01:00:00')); // at its daily limit
        $this->suppressions->addPermanent('a@dest.test', 'hard_bounce', 'test');
        $this->suppressions->addPermanent('b@dest.test', 'hard_bounce', 'test');
        $out = $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $this->assertSame(['suppressed', 'suppressed'], array_column($out['messages'], 'status'));

        // One live address needs a slot, and there is none.
        $e = $this->refusal(fn() => $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'live@dest.test']])));
        $this->assertSame('daily_limit', $e->errorCode);
    }

    public function test_the_row_ceiling_is_a_thousand_for_small_limits(): void
    {
        $this->suppressions->addPermanent('a@dest.test', 'hard_bounce', 'test');
        $this->suppressions->addPermanent('b@dest.test', 'hard_bounce', 'test');
        $key = $this->key(10);
        $this->fill($key['id'], 998, $this->today('01:00:00'), 'suppressed', 'hard_bounce');
        $out = $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $this->assertCount(2, $out['messages'], '998 + 2 is exactly the ceiling of 1000');
        $e = $this->refusal(fn() => $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']])));
        $this->assertSame([429, 'abuse_limit'], [$e->status, $e->errorCode]);
        $this->assertSame(1000, $this->rows());
    }

    public function test_the_row_ceiling_grows_to_five_times_a_big_daily_limit(): void
    {
        $this->suppressions->addPermanent('a@dest.test', 'hard_bounce', 'test');
        $this->suppressions->addPermanent('b@dest.test', 'hard_bounce', 'test');
        $key = $this->key(300); // ceiling 1500, not 1000
        $this->fill($key['id'], 1498, $this->today('01:00:00'), 'suppressed', 'hard_bounce');
        $out = $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $this->assertCount(2, $out['messages']);
        $e = $this->refusal(fn() => $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']])));
        $this->assertSame('abuse_limit', $e->errorCode);
    }

    public function test_the_row_ceiling_counts_every_status_and_spares_other_keys(): void
    {
        $key = $this->key(10);
        $this->fill($key['id'], 1000, $this->today('01:00:00'), 'delivered');
        $e = $this->refusal(fn() => $this->service()->send($key, $this->mail()));
        // The daily limit trips first for a live address, so the order of refusals is daily, then ceiling.
        $this->assertSame('daily_limit', $e->errorCode);

        // Free rows cost no quota but fill the ceiling: the daily check passes, the ceiling refuses.
        $this->suppressions->addPermanent('gone@dest.test', 'hard_bounce', 'test');
        $free = $this->key(10);
        $this->fill($free['id'], 1000, $this->today('01:00:00'), 'suppressed', 'hard_bounce');
        $e = $this->refusal(fn() => $this->service()->send($free, $this->mail(['to' => 'gone@dest.test'])));
        $this->assertSame('abuse_limit', $e->errorCode);

        $other = $this->key(10);
        $out = $this->service()->send($other, $this->mail(['to' => ['fresh@dest.test', 'gone@dest.test']]));
        $this->assertSame(['queued', 'suppressed'], array_column($out['messages'], 'status'));
    }

    // ---- warm-up cap ----

    public function test_the_warm_up_cap_allows_up_to_the_cap_and_refuses_the_next_message(): void
    {
        (new Settings($this->db))->set('warmup_cap', '3');
        $key = $this->key(100);
        $svc = $this->service(hourlyCap: 99);
        $svc->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test', 'c@dest.test']]));
        $e = $this->refusal(fn() => $svc->send($key, $this->mail(['to' => 'd@dest.test'])));
        $this->assertSame([429, 'warmup_limit'], [$e->status, $e->errorCode]);
        $this->assertStringContainsString('limit of 3', $e->getMessage());
    }

    public function test_suppressed_and_failed_rows_do_not_use_up_the_warm_up_cap(): void
    {
        (new Settings($this->db))->set('warmup_cap', '2');
        $key = $this->key(100);
        $this->fill($key['id'], 4, $this->today('01:00:00'), 'suppressed', 'hard_bounce');
        $this->fill($key['id'], 4, $this->today('01:00:00'), 'failed', 'recipient_domain_invalid');
        $out = $this->service()->send($key, $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $this->assertCount(2, $out['messages']);
    }

    public function test_a_send_that_adds_nothing_is_not_refused_at_the_warm_up_cap(): void
    {
        (new Settings($this->db))->set('warmup_cap', '1');
        $this->suppressions->addPermanent('gone@dest.test', 'hard_bounce', 'test');
        $this->suppressions->addPermanent('left@dest.test', 'hard_bounce', 'test');
        $svc = $this->service(hourlyCap: 99);
        $svc->send($this->key(), $this->mail(['to' => 'a@dest.test']));
        // Two addresses: one suppressed address alone is refused for its own reason.
        $out = $svc->send($this->key(), $this->mail(['to' => ['gone@dest.test', 'left@dest.test']]));
        $this->assertSame(['suppressed', 'suppressed'], array_column($out['messages'], 'status'));
    }

    public function test_the_warm_up_cap_is_shared_across_keys(): void
    {
        (new Settings($this->db))->set('warmup_cap', '2');
        $svc = $this->service(hourlyCap: 99);
        $svc->send($this->key(), $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $e = $this->refusal(fn() => $svc->send($this->key(), $this->mail(['to' => 'c@dest.test'])));
        $this->assertSame('warmup_limit', $e->errorCode);
    }

    public function test_the_daily_limit_is_checked_before_the_warm_up_cap(): void
    {
        (new Settings($this->db))->set('warmup_cap', '1');
        $e = $this->refusal(fn() => $this->service()->send($this->key(1), $this->mail(['to' => ['a@dest.test', 'b@dest.test']])));
        $this->assertSame('daily_limit', $e->errorCode);
    }

    // ---- per-address hourly cap ----

    public function test_the_hourly_cap_counts_across_keys_and_forgets_after_an_hour(): void
    {
        $svc = $this->service(hourlyCap: 2);
        $svc->send($this->key(), $this->mail());
        $svc->send($this->key(), $this->mail());
        $e = $this->refusal(fn() => $svc->send($this->key(), $this->mail()));
        $this->assertSame([429, 'recipient_rate'], [$e->status, $e->errorCode]);
        $this->assertStringContainsString('a@dest.test', $e->getMessage());

        // Age the two rows past the rolling hour: the address is open again.
        $this->db->query('UPDATE messages SET created_at = ?', [gmdate('Y-m-d H:i:s', time() - 3601)]);
        $out = $svc->send($this->key(), $this->mail());
        $this->assertSame('queued', $out['messages'][0]['status']);
    }

    public function test_one_address_over_the_hourly_cap_refuses_the_whole_batch(): void
    {
        $svc = $this->service(hourlyCap: 1);
        $svc->send($this->key(), $this->mail(['to' => 'busy@dest.test']));
        $before = $this->rows();
        $e = $this->refusal(fn() => $svc->send($this->key(), $this->mail(['to' => ['fresh@dest.test', 'busy@dest.test']])));
        $this->assertSame('recipient_rate', $e->errorCode);
        $this->assertSame($before, $this->rows(), 'the fresh address was not sent either');
    }

    public function test_suppressed_rows_do_not_count_toward_the_hourly_cap(): void
    {
        $key = $this->key();
        $this->fill($key['id'], 5, gmdate('Y-m-d H:i:s', time() - 60), 'suppressed', 'hard_bounce', 'a@dest.test');
        $out = $this->service(hourlyCap: 1)->send($key, $this->mail());
        $this->assertSame('queued', $out['messages'][0]['status']);
    }

    // ---- suppression and bad domains ----

    public function test_a_single_suppressed_recipient_is_an_error_but_among_several_it_is_just_a_row(): void
    {
        $this->suppressions->addPermanent('gone@dest.test', 'complaint', 'test');
        $svc = $this->service();
        $e = $this->refusal(fn() => $svc->send($this->key(), $this->mail(['to' => 'GONE@dest.test'])));
        $this->assertSame([422, 'recipient_suppressed'], [$e->status, $e->errorCode]);
        $this->assertStringContainsString('complaint', $e->getMessage());

        $out = $svc->send($this->key(), $this->mail(['to' => ['gone@dest.test', 'fine@dest.test']]));
        $this->assertSame(['suppressed', 'queued'], array_column($out['messages'], 'status'));
        $this->assertSame('complaint', $out['messages'][0]['reason']);
        $this->assertCount(1, glob($this->spool . '/*.eml'), 'only the live address was handed to the mail server');
    }

    public function test_every_recipient_suppressed_in_a_list_returns_rows_without_an_error(): void
    {
        $this->suppressions->addPermanent('a@dest.test', 'hard_bounce', 'test');
        $this->suppressions->addPermanent('b@dest.test', 'hard_bounce', 'test');
        $out = $this->service()->send($this->key(), $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $this->assertSame(['suppressed', 'suppressed'], array_column($out['messages'], 'status'));
        $this->assertSame([], glob($this->spool . '/*.eml'));
    }

    public function test_an_expired_suppression_no_longer_blocks(): void
    {
        $this->suppressions->add('lapsed@dest.test', 'soft_bounce', 'test', null, null, gmdate('Y-m-d H:i:s', time() - 5));
        $out = $this->service()->send($this->key(), $this->mail(['to' => 'lapsed@dest.test']));
        $this->assertSame('queued', $out['messages'][0]['status']);
    }

    public function test_a_dead_recipient_domain_fails_that_row_only_and_the_rest_is_sent(): void
    {
        $this->mx['dead.test'] = [];
        $out = $this->service()->send($this->key(), $this->mail(['to' => ['x@dead.test', 'ok@dest.test']]));
        $this->assertSame(['failed', 'queued'], array_column($out['messages'], 'status'));
        $this->assertSame('recipient_domain_invalid', $out['messages'][0]['reason']);
        $this->assertCount(1, glob($this->spool . '/*.eml'));
    }

    public function test_when_every_recipient_domain_is_dead_the_rows_are_kept_and_the_request_is_refused(): void
    {
        $this->mx['dead.test'] = [];
        $this->mx['gone.test'] = ['.'];
        $e = $this->refusal(fn() => $this->service()->send($this->key(), $this->mail(['to' => ['x@dead.test', 'y@gone.test']])));
        $this->assertSame([422, 'recipient_domain_invalid'], [$e->status, $e->errorCode]);
        $this->assertSame(2, (int) $this->db->one("SELECT COUNT(*) n FROM messages WHERE status = 'failed'")['n']);
        $this->assertSame([], glob($this->spool . '/*.eml'));
    }

    public function test_a_suppressed_address_and_a_dead_domain_together_are_not_all_invalid(): void
    {
        $this->suppressions->addPermanent('gone@dest.test', 'hard_bounce', 'test');
        $this->mx['dead.test'] = [];
        $out = $this->service()->send($this->key(), $this->mail(['to' => ['gone@dest.test', 'x@dead.test']]));
        $this->assertSame(['suppressed', 'failed'], array_column($out['messages'], 'status'));
    }

    // ---- delivery handoff failures ----

    private function failingSendmail(string $message = 'queue is on fire'): string
    {
        $bin = $this->spool . '/failing-sendmail';
        file_put_contents($bin, "#!/bin/sh\ncat >/dev/null\necho '$message' >&2\nexit 75\n");
        chmod($bin, 0755);
        return $bin;
    }

    public function test_a_long_handoff_error_is_cut_by_bytes_without_splitting_a_character(): void
    {
        $bin = $this->failingSendmail('z' . str_repeat('é', 400));
        $this->service($bin)->send($this->key(), $this->mail(['to' => ['a@dest.test']]));
        // Sendmail keeps 300 bytes of what the program said, the stored row 300 of the whole reason.
        $this->assertSame('sendmail exited 75: z' . str_repeat('é', 139), $this->db->one('SELECT detail FROM messages')['detail']);
        try {
            (new Sendmail($bin))->deliver('a@example.com', ['b@dest.test'], "Subject: x\r\n\r\n");
            $this->fail('expected the hand-off to fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('sendmail exited 75: z' . str_repeat('é', 149), $e->getMessage());
        }
    }

    public function test_a_failed_handoff_marks_every_queued_row_failed_with_the_error_text_and_still_answers(): void
    {
        $out = $this->service($this->failingSendmail())->send($this->key(), $this->mail(['to' => ['a@dest.test', 'b@dest.test']]));
        $this->assertSame(['failed', 'failed'], array_column($out['messages'], 'status'));
        $rows = $this->db->all('SELECT status, detail FROM messages');
        foreach ($rows as $r) {
            $this->assertSame('failed', $r['status']);
            $this->assertStringContainsString('sendmail exited 75', $r['detail']);
            $this->assertStringContainsString('queue is on fire', $r['detail']);
        }
    }

    public function test_a_failure_detail_is_cut_to_300_characters(): void
    {
        $this->service($this->failingSendmail(str_repeat('e', 600)))->send($this->key(), $this->mail());
        $this->assertLessThanOrEqual(300, strlen($this->db->one('SELECT detail FROM messages')['detail']));
    }

    public function test_a_missing_sendmail_binary_fails_the_row_instead_of_throwing(): void
    {
        $out = $this->service($this->spool . '/does-not-exist')->send($this->key(), $this->mail());
        $this->assertSame('failed', $out['messages'][0]['status']);
    }

    // ---- stored message size ----

    public function test_a_message_over_256_kib_is_sent_but_its_copy_is_not_kept_for_retry(): void
    {
        $this->service()->send($this->key(), $this->mail(['text' => str_repeat('x', SendService::RAW_KEEP_BYTES + 10), 'to' => 'big@dest.test']));
        $this->service()->send($this->key(), $this->mail(['text' => 'tiny', 'to' => 'small@dest.test']));
        $big = $this->db->one("SELECT raw_message, size FROM messages WHERE to_email = 'big@dest.test'");
        $small = $this->db->one("SELECT raw_message, size FROM messages WHERE to_email = 'small@dest.test'");
        $this->assertNull($big['raw_message']);
        $this->assertGreaterThan(SendService::RAW_KEEP_BYTES, (int) $big['size']);
        $this->assertNotNull($small['raw_message']);
        $this->assertCount(2, glob($this->spool . '/*.eml'), 'the big one was still handed over');
    }

    // ---- content scoring ----

    private function scorer(?int $score, string $rating = ContentScore::OKAY, bool $throws = false): ContentScorer
    {
        return new class($score, $rating, $throws) implements ContentScorer {
            public function __construct(private ?int $s, private string $r, private bool $t) {}
            public function score(string $subject, ?string $text, ?string $html): ?ContentScore
            {
                if ($this->t) throw new \RuntimeException('secret subject text: ' . $subject);
                return $this->s === null ? null : new ContentScore($this->s, $this->r, ['hype' => 2], ['BUY NOW']);
            }
        };
    }

    public function test_an_object_that_is_not_a_scorer_is_rejected_at_construction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service(scorer: new \stdClass());
    }

    public function test_a_throwing_scorer_logs_only_its_class_and_the_message_is_sent(): void
    {
        $out = $this->service(scorer: $this->scorer(null, throws: true))->send($this->key(), $this->mail(['subject' => 'Hello']));
        $this->assertSame('queued', $out['messages'][0]['status']);
        $this->assertCount(1, $this->warnings);
        $this->assertStringContainsString('RuntimeException', $this->warnings[0]);
        $this->assertStringNotContainsString('Hello', $this->warnings[0]);
        $this->assertNull($this->db->one('SELECT spam_score FROM messages')['spam_score']);
    }

    public function test_block_policy_refuses_below_the_minimum_and_allows_exactly_the_minimum(): void
    {
        $key = $this->key(100, null, ['spam_policy' => 'block', 'spam_min_score' => 40]);
        $e = $this->refusal(fn() => $this->service(scorer: $this->scorer(39, ContentScore::POOR))->send($key, $this->mail()));
        $this->assertSame([422, 'content_flagged'], [$e->status, $e->errorCode]);
        $this->assertSame(40, $e->details['min_score']);
        $this->assertSame(['BUY NOW'], $e->details['flagged']);
        $this->assertSame(0, $this->rows(), 'a block leaves no rows behind');

        $out = $this->service(scorer: $this->scorer(40))->send($key, $this->mail());
        $this->assertSame('queued', $out['messages'][0]['status']);
        $this->assertSame(40, $out['content']['score']);
    }

    public function test_warn_policy_adds_a_warning_only_for_a_poor_rating_and_off_hides_the_score(): void
    {
        $warnKey = $this->key(100, null, ['spam_policy' => 'warn']);
        $poor = $this->service(scorer: $this->scorer(10, ContentScore::POOR))->send($warnKey, $this->mail());
        $this->assertSame('content_poor', $poor['warnings'][0]['code']);
        $okay = $this->service(scorer: $this->scorer(70, ContentScore::OKAY))->send($warnKey, $this->mail(['to' => 'b@dest.test']));
        $this->assertArrayNotHasKey('warnings', $okay);
        $this->assertArrayHasKey('content', $okay);

        $off = $this->service(scorer: $this->scorer(10, ContentScore::POOR))->send($this->key(), $this->mail(['to' => 'c@dest.test']));
        $this->assertArrayNotHasKey('content', $off);
        // The score is still stored for the dashboard even when the key does not see it.
        $this->assertSame(10, (int) $this->db->one("SELECT spam_score FROM messages WHERE to_email = 'c@dest.test'")['spam_score']);
    }

    public function test_the_scorer_runs_once_per_request_not_once_per_recipient(): void
    {
        $calls = 0;
        $scorer = new class($calls) implements ContentScorer {
            public function __construct(private int &$calls) {}
            public function score(string $subject, ?string $text, ?string $html): ?ContentScore { $this->calls++; return null; }
        };
        $this->service(scorer: $scorer)->send($this->key(), $this->mail(['to' => ['a@dest.test', 'b@dest.test', 'c@dest.test']]));
        $this->assertSame(1, $calls);
    }

    // ---- email shape ----

    /** @return array<string, array{string, bool}> */
    public static function emails(): array
    {
        return [
            'plain' => ['a@b.test', true],
            'plus tag' => ['a+tag@b.test', true],
            'hyphenated domain' => ['a@b-c.test', true],
            'single label domain' => ['a@localhost', false],
            'no at' => ['ab.test', false],
            'two ats' => ['a@b@c.test', false],
            'trailing dot in domain' => ['a@b.test.', false],
            'leading dot in local part' => ['.a@b.test', false],
            'space' => ['a b@c.test', false],
            'unicode local part' => ['é@b.test', false],
            'unicode domain' => ['a@bücher.test', false],
            'punycode domain' => ['a@xn--bcher-kva.test', true],
            'newline injection' => ["a@b.test\nBcc: x@y.test", false],
            'ip literal' => ['a@[1.2.3.4]', false],
            'quoted local part' => ['"a"@b.test', false],
            'empty' => ['', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emails')]
    public function test_valid_email_accepts_plain_dot_atom_addresses_only(string $email, bool $valid): void
    {
        $this->assertSame($valid, SendService::validEmail($email));
    }

    public function test_an_address_of_254_characters_passes_and_255_does_not(): void
    {
        $local = str_repeat('a', 64);
        $at254 = $local . '@' . str_repeat('d', 63) . '.' . str_repeat('d', 63) . '.' . str_repeat('d', 61);
        $this->assertSame(254, strlen($at254));
        $this->assertTrue(SendService::validEmail($at254));
        $this->assertFalse(SendService::validEmail($at254 . 'd'));
    }
}
