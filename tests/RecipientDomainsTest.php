<?php // tests/RecipientDomainsTest.php
namespace App\Tests;
use App\Mail\RecipientDomains;
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

final class RecipientDomainsTest extends TestCase
{
    private Database $db;
    private int $lookups = 0;

    protected function setUp(): void
    {
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__) . '/app']);
        $this->db = $app->container->make(Database::class);
        (require dirname(__DIR__) . '/app/migrations/015_create_dns_cache.php')->up($this->db);
    }

    /** @param array<string, array<string, list<string>|null>> $zone */
    private function domains(array $zone): RecipientDomains
    {
        return new RecipientDomains($this->db, function (string $d, string $t) use ($zone): ?array {
            $this->lookups++;
            return array_key_exists($t, $zone[$d] ?? []) ? $zone[$d][$t] : [];
        });
    }

    public function test_uncached_lookups_are_capped_per_request_and_the_rest_are_unknown(): void
    {
        $names = array_map(fn($i) => "d$i.test", range(1, 15));
        $zone = array_fill_keys($names, ['MX' => ['mx.test']]);
        $out = $this->domains($zone)->check($names);
        $this->assertSame(10, $this->lookups);
        $this->assertSame(10, count(array_filter($out, fn($v) => $v === 'valid')));
        $this->assertSame(5, count(array_filter($out, fn($v) => $v === 'unknown')));
    }

    public function test_cached_domains_do_not_use_up_the_lookup_cap(): void
    {
        $names = array_map(fn($i) => "d$i.test", range(1, 12));
        $svc = $this->domains(array_fill_keys($names, ['MX' => ['mx.test']]));
        $svc->check(array_slice($names, 0, 10));
        $this->lookups = 0;
        $out = $svc->check($names);
        $this->assertSame(2, $this->lookups);
        $this->assertSame([], array_filter($out, fn($v) => $v !== 'valid'));
    }

    public function test_domain_with_mx_is_valid(): void
    {
        $this->assertSame(['ok.test' => 'valid'], $this->domains(['ok.test' => ['MX' => ['mx.ok.test']]])->check(['ok.test']));
    }

    public function test_domain_with_only_an_address_record_is_valid(): void
    {
        $this->assertSame(['a.test' => 'valid'], $this->domains(['a.test' => ['A' => ['192.0.2.1']]])->check(['a.test']));
        $this->assertSame(['v6.test' => 'valid'], $this->domains(['v6.test' => ['AAAA' => ['2001:db8::1']]])->check(['v6.test']));
    }

    public function test_typo_domain_with_no_records_is_invalid(): void
    {
        $this->assertSame(['gmial.test' => 'invalid'], $this->domains([])->check(['gmial.test']));
    }

    public function test_null_mx_is_invalid_even_with_an_address_record(): void
    {
        $zone = ['no.test' => ['MX' => ['.'], 'A' => ['192.0.2.1']]];
        $this->assertSame(['no.test' => 'invalid'], $this->domains($zone)->check(['no.test']));
    }

    public function test_servfail_or_timeout_is_unknown_and_not_cached(): void
    {
        $d = $this->domains(['slow.test' => ['MX' => null, 'A' => null, 'AAAA' => null]]);
        $this->assertSame(['slow.test' => 'unknown'], $d->check(['slow.test']));
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM dns_cache')['n']);
    }

    public function test_a_failed_mx_lookup_alone_never_blocks(): void
    {
        $this->assertSame(['x.test' => 'unknown'], $this->domains(['x.test' => ['MX' => null]])->check(['x.test']));
    }

    public function test_second_check_is_served_from_the_cache(): void
    {
        $d = $this->domains(['ok.test' => ['MX' => ['mx.ok.test']]]);
        $d->check(['ok.test']);
        $first = $this->lookups;
        $d->check(['ok.test']);
        $this->assertSame($first, $this->lookups);
    }

    public function test_cache_expires_after_an_hour_for_valid_and_ten_minutes_for_invalid(): void
    {
        $d = $this->domains(['ok.test' => ['MX' => ['mx.ok.test']]]);
        $d->check(['ok.test', 'bad.test']);
        $stamp = fn(int $ago) => gmdate('Y-m-d H:i:s', time() - $ago);
        $this->db->query("UPDATE dns_cache SET checked_at = ? WHERE name = 'ok.test'", [$stamp(3000)]);
        $this->db->query("UPDATE dns_cache SET checked_at = ? WHERE name = 'bad.test'", [$stamp(700)]);
        $before = $this->lookups;
        $d->check(['ok.test']);
        $this->assertSame($before, $this->lookups, 'valid verdict is still fresh at 50 minutes');
        $d->check(['bad.test']);
        $this->assertGreaterThan($before, $this->lookups, 'invalid verdict is stale after 10 minutes');
    }

    public function test_the_dev_switch_accepts_every_domain_without_a_lookup_or_a_cache_row(): void
    {
        $d = new RecipientDomains($this->db, function (): ?array { $this->lookups++; return []; }, true);
        $this->assertSame(['nowhere.invalid' => 'valid'], $d->check(['nowhere.invalid']));
        $this->assertSame(0, $this->lookups);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM dns_cache')['n']);
    }

    public function test_the_environment_variable_turns_the_switch_on_only_for_a_clear_yes(): void
    {
        $lookup = fn (): ?array => [];
        try {
            foreach (['1' => 'valid', 'true' => 'valid', 'yes' => 'valid', 'on' => 'valid', '0' => 'invalid', 'false' => 'invalid', '' => 'invalid'] as $value => $want) {
                putenv('KIPSEND_SKIP_RECIPIENT_DNS=' . $value);
                $this->assertSame($want, (new RecipientDomains($this->db, $lookup))->check(['x.invalid'])['x.invalid'], "value '$value'");
                $this->db->query('DELETE FROM dns_cache');
            }
        } finally {
            putenv('KIPSEND_SKIP_RECIPIENT_DNS');
        }
        $this->assertSame('invalid', (new RecipientDomains($this->db, $lookup))->check(['y.invalid'])['y.invalid'], 'off by default');
    }
}
