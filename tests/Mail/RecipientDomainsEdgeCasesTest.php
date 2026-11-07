<?php // tests/Mail/RecipientDomainsEdgeCasesTest.php
namespace App\Tests\Mail;

use App\Mail\RecipientDomains;
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

/** Verdict rules and cache windows of the recipient-domain check, with a scripted resolver and a real cache table. */
final class RecipientDomainsEdgeCasesTest extends TestCase
{
    private Database $db;
    /** @var list<string> every "type domain" the resolver was asked */
    private array $asked = [];

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app']);
        $this->db = $app->container->make(Database::class);
        (require $root . '/app/migrations/015_create_dns_cache.php')->up($this->db);
    }

    /** @param array<string, array<string, list<string>|null>> $zone domain => type => answer (null is a failed lookup); a type left out answers "no records" */
    private function check(array $zone, array $domains, ?bool $skip = false): array
    {
        $rd = new RecipientDomains($this->db, function (string $d, string $t) use ($zone): ?array {
            $this->asked[] = "$t $d";
            return array_key_exists($t, $zone[$d] ?? []) ? $zone[$d][$t] : [];
        }, $skip);
        return $rd->check($domains);
    }

    private function cacheRow(string $domain): ?array
    {
        return $this->db->one('SELECT * FROM dns_cache WHERE name = ?', [$domain]);
    }

    private function age(string $domain, int $seconds): void
    {
        $this->db->query('UPDATE dns_cache SET checked_at = ? WHERE name = ?', [gmdate('Y-m-d H:i:s', time() - $seconds), $domain]);
    }

    public function test_the_skip_switch_calls_everything_valid_without_asking_dns_or_caching(): void
    {
        $out = $this->check([], ['dead.test', 'also-dead.test'], skip: true);
        $this->assertSame(['dead.test' => 'valid', 'also-dead.test' => 'valid'], $out);
        $this->assertSame([], $this->asked);
        $this->assertNull($this->cacheRow('dead.test'));
    }

    public function test_an_empty_list_asks_nothing(): void
    {
        $this->assertSame([], $this->check([], []));
        $this->assertSame([], $this->asked);
    }

    public function test_a_duplicate_domain_is_looked_up_once(): void
    {
        $out = $this->check(['a.test' => ['MX' => ['mx.a.test']]], ['a.test', 'a.test', 'a.test']);
        $this->assertSame(['a.test' => 'valid'], $out);
        $this->assertSame(['MX a.test'], $this->asked);
    }

    public function test_a_lone_dot_target_is_the_null_mx_and_is_invalid(): void
    {
        $this->assertSame('invalid', $this->check(['n.test' => ['MX' => ['.']]], ['n.test'])['n.test']);
        $this->assertSame('valid', $this->check(['m.test' => ['MX' => ['.m.test']]], ['m.test'])['m.test'], 'a host that merely starts with a dot is not the root');
    }

    public function test_a_null_mx_next_to_a_real_one_is_still_valid(): void
    {
        $this->assertSame('valid', $this->check(['a.test' => ['MX' => ['.', 'mx.a.test']]], ['a.test'])['a.test']);
    }

    public function test_a_null_mx_does_not_fall_back_to_address_records(): void
    {
        $out = $this->check(['a.test' => ['MX' => ['.'], 'A' => ['192.0.2.1']]], ['a.test']);
        $this->assertSame('invalid', $out['a.test']);
        $this->assertSame(['MX a.test'], $this->asked);
    }

    public function test_an_mx_host_with_case_and_a_trailing_dot_is_valid(): void
    {
        $this->assertSame('valid', $this->check(['a.test' => ['MX' => ['MX.A.TEST.']]], ['a.test'])['a.test']);
    }

    public function test_without_mx_an_a_record_or_an_aaaa_record_is_enough(): void
    {
        $this->assertSame('valid', $this->check(['a.test' => ['A' => ['192.0.2.1']]], ['a.test'])['a.test']);
        $this->asked = [];
        $this->assertSame('valid', $this->check(['b.test' => ['AAAA' => ['2001:db8::1']]], ['b.test'])['b.test']);
        $this->assertSame(['MX b.test', 'A b.test', 'AAAA b.test'], $this->asked);
    }

    public function test_nothing_at_all_is_invalid_when_every_answer_was_definite(): void
    {
        $this->assertSame('invalid', $this->check([], ['gone.test'])['gone.test']);
    }

    public function test_one_failed_lookup_keeps_a_dead_looking_domain_unknown_and_uncached(): void
    {
        foreach (['MX', 'A', 'AAAA'] as $failing) {
            $domain = strtolower($failing) . '.test';
            $zone = [$domain => [$failing => null]];
            $this->assertSame('unknown', $this->check($zone, [$domain])[$domain], "$failing failed");
            $this->assertNull($this->cacheRow($domain), 'an unknown verdict must not be remembered');
        }
    }

    public function test_a_failed_mx_lookup_with_a_good_a_record_is_still_valid(): void
    {
        $this->assertSame('valid', $this->check(['a.test' => ['MX' => null, 'A' => ['192.0.2.1']]], ['a.test'])['a.test']);
    }

    public function test_a_failed_a_lookup_does_not_hide_a_good_aaaa_record(): void
    {
        $this->assertSame('valid', $this->check(['a.test' => ['A' => null, 'AAAA' => ['2001:db8::1']]], ['a.test'])['a.test']);
    }

    public function test_a_valid_verdict_is_reused_for_an_hour_and_not_a_second_longer(): void
    {
        $zone = ['a.test' => ['MX' => ['mx.a.test']]];
        $this->check($zone, ['a.test']);
        $this->age('a.test', 3590);
        $this->asked = [];
        $this->assertSame('valid', $this->check([], ['a.test'])['a.test'], 'the cached answer wins over a resolver that would now say invalid');
        $this->assertSame([], $this->asked);

        $this->age('a.test', 3601);
        $this->assertSame('invalid', $this->check([], ['a.test'])['a.test']);
        $this->assertNotEmpty($this->asked);
    }

    public function test_an_invalid_verdict_is_retried_after_ten_minutes_not_an_hour(): void
    {
        $this->check([], ['fixed.test']);
        $this->age('fixed.test', 590);
        $this->assertSame('invalid', $this->check(['fixed.test' => ['MX' => ['mx.fixed.test']]], ['fixed.test'])['fixed.test']);

        $this->age('fixed.test', 610);
        $this->assertSame('valid', $this->check(['fixed.test' => ['MX' => ['mx.fixed.test']]], ['fixed.test'])['fixed.test']);
        $this->assertSame('valid', $this->cacheRow('fixed.test')['result'], 'the row is replaced, not duplicated');
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM dns_cache')['n']);
    }

    public function test_cached_domains_do_not_use_up_the_ten_lookup_allowance(): void
    {
        $zone = [];
        $names = [];
        for ($i = 1; $i <= 14; $i++) {
            $zone["d$i.test"] = ['MX' => ["mx.d$i.test"]];
            $names[] = "d$i.test";
        }
        $this->check($zone, array_slice($names, 0, 4)); // four now cached
        $this->asked = [];
        $out = $this->check($zone, $names);
        $this->assertSame(['valid'], array_values(array_unique($out)), 'four cached plus ten fresh lookups cover all fourteen');
        $this->assertCount(14, $out);
        $this->assertCount(10, $this->asked);
    }

    public function test_domains_past_the_allowance_are_unknown_and_left_uncached_so_a_later_request_checks_them(): void
    {
        $zone = [];
        $names = [];
        for ($i = 1; $i <= 12; $i++) { $zone["d$i.test"] = ['MX' => ["mx.d$i.test"]]; $names[] = "d$i.test"; }
        $out = $this->check($zone, $names);
        $this->assertSame(['unknown', 'unknown'], [$out['d11.test'], $out['d12.test']]);
        $this->assertNull($this->cacheRow('d11.test'));
        $this->assertSame('valid', $this->check($zone, ['d11.test'])['d11.test']);
    }

    public function test_a_future_dated_cache_row_is_trusted_not_crashed_on(): void
    {
        $this->db->query("INSERT INTO dns_cache (name, result, checked_at) VALUES ('f.test', 'invalid', ?)", [gmdate('Y-m-d H:i:s', time() + 7200)]);
        $this->assertSame('invalid', $this->check(['f.test' => ['MX' => ['mx.f.test']]], ['f.test'])['f.test']);
    }
}
