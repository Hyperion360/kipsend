<?php // tests/Dns/MtaStsTest.php
namespace App\Tests\Dns;

use App\Dns\{CheckResult, DomainChecker, Records};
use App\Mail\MtaSts;
use App\Provider\ProviderConfig;
use App\Tests\Dashboard\DashboardTestCase;

/** MTA-STS (RFC 8461): the two optional DNS records and their check. Off unless the operator asks. */
final class MtaStsTest extends DashboardTestCase
{
    private const DOMAIN = ['name' => 'Example.com', 'bounce_domain' => 'Bounces.example.com'];
    private const IP = '192.0.2.10';
    private const HELO = 'mail.sender.test';
    private const TXT = '_mta-sts.bounces.example.com';
    private const HOST = 'mta-sts.bounces.example.com';

    private static function published(string $mode = 'testing'): string
    {
        return 'v=STSv1; id=' . MtaSts::id($mode, self::HELO);
    }

    private static function goodZone(string $mode = 'testing'): array
    {
        return [self::TXT => ['TXT' => [self::published($mode)]], self::HOST => ['A' => [self::IP]]];
    }

    /** @return array<string, CheckResult> */
    private static function check(array $zone, ?string $mode = 'testing', string $ip = self::IP, ?ProviderConfig $p = null): array
    {
        $checker = new DomainChecker((new FakeZone($zone))->resolver(), $ip, self::HELO, $p ?? new ProviderConfig(), $mode);
        return array_column($checker->check(self::DOMAIN, []), null, 'name');
    }

    public function test_the_id_is_sixteen_hex_and_follows_mode_mx_and_max_age(): void
    {
        foreach (['testing', 'enforce', 'none'] as $mode) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', MtaSts::id($mode, self::HELO));
        }
        $ids = [MtaSts::id('testing', self::HELO), MtaSts::id('enforce', self::HELO), MtaSts::id('none', self::HELO), MtaSts::id('testing', 'mx2.sender.test')];
        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame(substr(hash('sha256', "testing\nmail.sender.test\n86400"), 0, 16), $ids[0], 'max_age is part of the hash');
        $this->assertSame([86400, 604800, 86400], [MtaSts::maxAge('testing'), MtaSts::maxAge('enforce'), MtaSts::maxAge('none')]);
    }

    public function test_an_unrecognised_mode_is_testing(): void
    {
        $this->assertSame('enforce', MtaSts::mode(' Enforce '));
        $this->assertSame('none', MtaSts::mode('NONE'));
        foreach (['', 'testing', 'on', 'enforced'] as $v) $this->assertSame('testing', MtaSts::mode($v), $v);
    }

    public function test_the_config_reads_the_flag_like_attachments_and_the_mode_defaults_to_testing(): void
    {
        $before = [getenv('KIPSEND_MTA_STS'), getenv('KIPSEND_MTA_STS_MODE')];
        try {
            $read = fn (): array => (require dirname(__DIR__, 2) . '/config.php')['kipsend'];
            putenv('KIPSEND_MTA_STS');
            putenv('KIPSEND_MTA_STS_MODE');
            $this->assertFalse($read()['mta_sts']);
            $this->assertSame('testing', $read()['mta_sts_mode']);
            foreach (['1', 'true', 'yes', ' On '] as $v) {
                putenv("KIPSEND_MTA_STS=$v");
                $this->assertTrue($read()['mta_sts'], $v);
            }
            foreach (['', '0', 'false', 'off', 'enabled'] as $v) {
                putenv("KIPSEND_MTA_STS=$v");
                $this->assertFalse($read()['mta_sts'], $v);
            }
            putenv('KIPSEND_MTA_STS_MODE=enforce');
            $this->assertSame('enforce', $read()['mta_sts_mode']);
        } finally {
            putenv($before[0] === false ? 'KIPSEND_MTA_STS' : "KIPSEND_MTA_STS={$before[0]}");
            putenv($before[1] === false ? 'KIPSEND_MTA_STS_MODE' : "KIPSEND_MTA_STS_MODE={$before[1]}");
        }
    }

    public function test_records_add_the_policy_id_and_the_policy_host_when_on(): void
    {
        foreach ([[self::IP, 'A'], ['2001:db8::10', 'AAAA']] as [$ip, $type]) {
            $off = Records::for(self::DOMAIN, [], $ip, self::HELO);
            $on = Records::for(self::DOMAIN, [], $ip, self::HELO, null, 'enforce');
            $this->assertSame($off, array_slice($on, 0, count($off)), 'the other rows are untouched');
            $added = array_map(fn ($r) => [$r['check'], $r['host'], $r['type'], $r['value']], array_slice($on, count($off)));
            $this->assertSame([
                ['mta_sts', self::TXT, 'TXT', self::published('enforce')],
                ['mta_sts', self::HOST, $type, $ip],
            ], $added);
        }
    }

    public function test_records_are_unchanged_when_off_relaying_or_unconfigured(): void
    {
        $plain = Records::for(self::DOMAIN, [], self::IP, self::HELO);
        $this->assertSame($plain, Records::for(self::DOMAIN, [], self::IP, self::HELO, null, null));
        $this->assertNotContains('mta_sts', array_column($plain, 'check'));
        foreach (['ses', 'acs'] as $name) {
            $p = new ProviderConfig($name);
            $this->assertSame(Records::for(self::DOMAIN, [], self::IP, self::HELO, $p), Records::for(self::DOMAIN, [], self::IP, self::HELO, $p, 'testing'), $name);
        }
        foreach ([['', self::HELO], [self::IP, '']] as [$ip, $helo]) {
            $this->assertSame(Records::for(self::DOMAIN, [], $ip, $helo), Records::for(self::DOMAIN, [], $ip, $helo, null, 'testing'));
        }
    }

    public function test_the_check_passes_when_both_records_are_right(): void
    {
        $this->assertSame('pass', self::check(self::goodZone())['mta_sts']->status);
        $v6 = [self::TXT => ['TXT' => [self::published()]], self::HOST => ['AAAA' => ['2001:0db8:0::10']]];
        $this->assertSame('pass', self::check($v6, 'testing', '2001:db8::10')['mta_sts']->status);
        $other = self::goodZone();
        $other[self::TXT]['TXT'][] = 'some-other-verification=1';
        $this->assertSame('pass', self::check($other)['mta_sts']->status, 'unrelated TXT strings are ignored');
    }

    public function test_the_check_is_absent_and_the_rest_unchanged_when_off_or_relaying(): void
    {
        $this->assertArrayNotHasKey('mta_sts', self::check(self::goodZone(), null));
        $ses = new ProviderConfig('ses');
        $this->assertEquals(self::check(self::goodZone(), null, self::IP, $ses), self::check(self::goodZone(), 'testing', self::IP, $ses));
        $on = self::check(self::goodZone());
        unset($on['mta_sts']);
        $this->assertEquals(self::check(self::goodZone(), null), $on);
    }

    public function test_the_check_warns_about_each_way_the_records_can_be_wrong(): void
    {
        $cases = [
            'missing TXT' => [[self::HOST => ['A' => [self::IP]]], 'No MTA-STS record', self::published()],
            'stale id' => [[self::TXT => ['TXT' => [self::published('enforce')]]] + self::goodZone(), 'id', self::published()],
            'two records' => [[self::TXT => ['TXT' => [self::published(), 'v=STSv1; id=abc']]] + self::goodZone(), 'ignore', self::published()],
            'no address' => [[self::TXT => ['TXT' => [self::published()]]], self::HOST, self::HOST . '. A ' . self::IP],
            'wrong address' => [[self::HOST => ['A' => ['198.51.100.9']]] + self::goodZone(), self::HOST, self::HOST . '. A ' . self::IP],
        ];
        foreach ($cases as $case => [$zone, $says, $expected]) {
            $r = self::check($zone)['mta_sts'];
            $this->assertSame('warn', $r->status, $case);
            $this->assertStringContainsString($says, $r->message, $case);
            $this->assertSame($expected, $r->expected, $case);
        }
    }

    public function test_a_failed_lookup_is_unknown(): void
    {
        foreach ([[self::TXT => ['TXT' => 'timeout']] + self::goodZone(), [self::HOST => ['A' => 'error']] + self::goodZone()] as $zone) {
            $this->assertSame('unknown', self::check($zone)['mta_sts']->status);
        }
    }

    public function test_a_next_key_verdict_goes_once_no_key_is_waiting(): void
    {
        // Switched on from the command line, the key is no longer "next" but its old failure was still on file.
        $this->db->query("INSERT INTO dns_checks (domain_id, \"check\", status, message, checked_at) VALUES (1, 'dkim_next', 'fail', 'x', '2026-11-01 00:00:00')");
        $this->useServices([])->checkRunner()->runDomain('example.com');
        $this->assertNull($this->db->one("SELECT 1 AS x FROM dns_checks WHERE domain_id = 1 AND \"check\" = 'dkim_next'"));
    }

    public function test_the_old_row_disappears_once_the_flag_goes_off(): void
    {
        $this->db->query("INSERT INTO dns_checks (domain_id, \"check\", status, message, checked_at) VALUES (2, 'mta_sts', 'pass', 'x', '2026-11-01 00:00:00')");
        $this->db->query("INSERT INTO dns_checks (domain_id, \"check\", status, message, checked_at) VALUES (NULL, 'ptr', 'pass', 'x', '2026-11-01 00:00:00')");
        $rows = fn (): array => array_column($this->db->all("SELECT domain_id FROM dns_checks WHERE \"check\" = 'mta_sts' ORDER BY domain_id"), 'domain_id');

        $this->useServices(['mta_sts' => true])->checkRunner()->runDomain('example.com');
        $this->assertSame([1, 2], $rows());
        $this->useServices(['mta_sts' => false])->checkRunner()->runDomain('example.com');
        $this->assertSame([2], $rows(), "only this domain's row goes");
        $this->assertNotNull($this->db->one("SELECT 1 AS x FROM dns_checks WHERE domain_id IS NULL AND \"check\" = 'ptr'"));
    }

    public function test_the_domain_page_shows_the_two_records_and_their_verdict_when_on(): void
    {
        $this->assertStringNotContainsString('mta-sts', $this->ok($this->admin->get('/domains/show/1')));

        $this->useServices(['mta_sts' => true, 'mta_sts_mode' => 'Enforce']);
        $this->zone->zone = self::goodZone('enforce');
        $body = $this->ok($this->admin->get('/domains/show/1'));
        foreach ([self::TXT, self::HOST, self::published('enforce')] as $s) $this->assertStringContainsString($s, $body);

        $this->admin->postWithToken('/domains/check/1');
        $this->assertSame('pass', $this->db->one("SELECT status FROM dns_checks WHERE domain_id = 1 AND \"check\" = 'mta_sts'")['status']);
        $this->assertStringContainsString('<th scope="row">MTA-STS</th>', $this->ok($this->admin->get('/domains/show/1')));
    }
}
