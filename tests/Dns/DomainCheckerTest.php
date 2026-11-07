<?php // tests/Dns/DomainCheckerTest.php
namespace App\Tests\Dns;

use App\Dns\{CheckResult, DkimKeys, DomainChecker, Resolver};
use PHPUnit\Framework\TestCase;

final class DomainCheckerTest extends TestCase
{
    private const IP = '192.0.2.10';
    private const KEY = 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAabcdef';

    /** @param array<string, array<string, list<string>|string>> $zone */
    private function checker(array $zone): DomainChecker
    {
        return new DomainChecker((new FakeZone($zone))->resolver(), self::IP, 'mail.sender.test');
    }

    /** @return array<string, CheckResult> */
    private function results(array $zone, ?array $keys = null): array
    {
        $keys ??= [['selector' => 'ks202611', 'public_key' => self::KEY, 'status' => 'active']];
        $out = [];
        foreach ($this->checker($zone)->check(['name' => 'example.test', 'bounce_domain' => 'bounces.example.test'], $keys) as $r) $out[$r->name] = $r;
        return $out;
    }

    private function dkim(array $zone, ?array $keys = null): CheckResult { return $this->results($zone, $keys)['dkim']; }
    private function spf(array $txt, array $more = []): CheckResult
    {
        return $this->results(array_replace_recursive(['example.test' => ['TXT' => $txt]], $more))['spf'];
    }

    public function test_dkim_ok_ignores_spacing_tag_order_and_split_strings(): void
    {
        $half = intdiv(strlen(self::KEY), 2);
        // The fake joins nothing itself, so a split string arrives already joined by the resolver.
        $txt = 'k=rsa;  p= ' . substr(self::KEY, 0, $half) . ' ' . substr(self::KEY, $half) . ' ; v=DKIM1';
        $r = $this->dkim(['ks202611._domainkey.example.test' => ['TXT' => [$txt]]]);
        $this->assertSame('pass', $r->status);
    }

    public function test_dkim_missing_and_different_are_told_apart(): void
    {
        $missing = $this->dkim([]);
        $this->assertSame('fail', $missing->status);
        $this->assertStringContainsString('No DKIM record found', $missing->message);
        $this->assertSame('v=DKIM1; k=rsa; p=' . self::KEY, $missing->expected);

        $differs = $this->dkim(['ks202611._domainkey.example.test' => ['TXT' => ['v=DKIM1; k=rsa; p=OTHERKEY']]]);
        $this->assertSame('fail', $differs->status);
        $this->assertStringContainsString('different', $differs->message);
    }

    public function test_dkim_delegated_by_cname_counts(): void
    {
        $r = $this->dkim([
            'ks202611._domainkey.example.test' => ['CNAME' => ['ks.dkim.hosted.test.']],
            'ks.dkim.hosted.test' => ['TXT' => ['v=DKIM1; p=' . self::KEY]],
        ]);
        $this->assertSame('pass', $r->status);
    }

    public function test_a_timeout_is_unknown_not_fail(): void
    {
        $this->assertSame('unknown', $this->dkim(['ks202611._domainkey.example.test' => ['TXT' => 'timeout']])->status);
        $this->assertSame('unknown', $this->results(['example.test' => ['TXT' => 'timeout']])['spf']->status);
        $this->assertSame('unknown', $this->results(['bounces.example.test' => ['MX' => 'error']])['bounce_mx']->status);
    }

    public function test_rotation_checks_both_the_active_and_the_pending_key(): void
    {
        $keys = [
            ['selector' => 'old', 'public_key' => self::KEY, 'status' => 'active'],
            ['selector' => 'new', 'public_key' => 'NEWKEY', 'status' => 'pending'],
        ];
        $r = $this->results(['old._domainkey.example.test' => ['TXT' => ['v=DKIM1; p=' . self::KEY]]], $keys);
        $this->assertSame('pass', $r['dkim']->status);
        $this->assertSame('fail', $r['dkim_next']->status);
    }

    public function test_spf_passes_for_ip4_and_for_a_and_mx_and_include(): void
    {
        $this->assertSame('pass', $this->spf(['v=spf1 ip4:192.0.2.0/24 -all'])->status);
        $this->assertSame('pass', $this->spf(['v=spf1 a -all'], ['example.test' => ['TXT' => ['v=spf1 a -all'], 'A' => [self::IP]]])->status);
        $this->assertSame('pass', $this->spf(['v=spf1 mx ~all'], ['example.test' => ['MX' => ['10 mx.example.test'], 'TXT' => ['v=spf1 mx ~all']], 'mx.example.test' => ['A' => [self::IP]]])->status);
        $this->assertSame('pass', $this->spf(['v=spf1 include:other.test include:ours.test -all'], [
            'other.test' => ['TXT' => ['v=spf1 ip4:203.0.113.0/24 -all']],
            'ours.test' => ['TXT' => ['v=spf1 ip4:' . self::IP . ' -all']],
        ])->status);
    }

    public function test_spf_with_two_records_fails_with_a_merged_value(): void
    {
        $r = $this->spf(['v=spf1 include:a.test -all', 'v=spf1 include:b.test ~all']);
        $this->assertSame('fail', $r->status);
        $this->assertSame('v=spf1 ip4:192.0.2.10 include:a.test include:b.test ~all', $r->expected);
    }

    public function test_spf_that_omits_our_ip_fails_and_other_providers_alone_do_not_fail_it(): void
    {
        $r = $this->spf(['v=spf1 include:other.test -all'], ['other.test' => ['TXT' => ['v=spf1 ip4:203.0.113.1 -all']]]);
        $this->assertSame('fail', $r->status);
        $this->assertSame('v=spf1 ip4:192.0.2.10 include:other.test -all', $r->expected);
        $this->assertSame('fail', $this->results([])['spf']->status);
    }

    public function test_spf_without_all_warns(): void
    {
        $this->assertSame('warn', $this->spf(['v=spf1 ip4:192.0.2.10'])->status);
        $this->assertSame('warn', $this->spf(['v=spf1 ip4:192.0.2.10 ?all'])->status);
    }

    public function test_spf_with_eleven_lookups_warns(): void
    {
        $zone = [];
        $terms = '';
        for ($i = 1; $i <= 11; $i++) {
            $terms .= " include:p$i.test";
            $zone["p$i.test"] = ['TXT' => ['v=spf1 ip4:203.0.113.' . $i . ' -all']];
        }
        $r = $this->spf(['v=spf1 ip4:192.0.2.10' . $terms . ' -all'], $zone);
        $this->assertSame('warn', $r->status);
        $this->assertStringContainsString('11 DNS lookups', $r->message);

        $ten = $this->spf(['v=spf1 ip4:192.0.2.10' . str_replace(' include:p11.test', '', $terms) . ' -all'], $zone);
        $this->assertSame('pass', $ten->status);
    }

    public function test_spf_lookups_count_through_nested_includes_and_survive_a_cycle(): void
    {
        $zone = [
            'a.test' => ['TXT' => ['v=spf1 include:b.test -all']],
            'b.test' => ['TXT' => ['v=spf1 include:a.test include:example.test -all']],
        ];
        $r = $this->spf(['v=spf1 include:a.test ip4:192.0.2.10 -all'], $zone);
        $this->assertSame('pass', $r->status); // terminates despite a -> b -> a and b -> example -> a
    }

    public function test_spf_redirect_supplies_the_policy(): void
    {
        $r = $this->spf(['v=spf1 redirect=_spf.example.test'], ['_spf.example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']]]);
        $this->assertSame('pass', $r->status);
    }

    public function test_bounce_mx_pass_and_failures(): void
    {
        $good = ['bounces.example.test' => ['MX' => ['10 mail.sender.test.']], 'mail.sender.test' => ['A' => [self::IP]]];
        $this->assertSame('pass', $this->results($good)['bounce_mx']->status);

        $none = $this->results([])['bounce_mx'];
        $this->assertSame('fail', $none->status);
        $this->assertSame('bounces.example.test. MX 10 mail.sender.test.', $none->expected);

        $wrong = $this->results(['bounces.example.test' => ['MX' => ['10 elsewhere.test']]])['bounce_mx'];
        $this->assertStringContainsString('not to this server', $wrong->message);

        $badA = $this->results(['bounces.example.test' => ['MX' => ['10 mail.sender.test']], 'mail.sender.test' => ['A' => ['198.51.100.1']]])['bounce_mx'];
        $this->assertSame('fail', $badA->status);
        $this->assertSame('mail.sender.test. A ' . self::IP, $badA->expected);
    }

    public function test_dmarc_missing_none_and_enforcing(): void
    {
        $this->assertSame('warn', $this->results([])['dmarc']->status);
        $none = $this->results(['_dmarc.example.test' => ['TXT' => ['v=DMARC1; p=none; rua=mailto:r@example.test']]])['dmarc'];
        $this->assertSame('warn', $none->status);
        $this->assertStringContainsString('p=quarantine', (string) $none->expected);
        $this->assertSame('pass', $this->results(['_dmarc.example.test' => ['TXT' => ['v=DMARC1; p=reject']]])['dmarc']->status);
    }

    public function test_alignment(): void
    {
        $this->assertSame('pass', $this->results([])['alignment']->status);
        $out = $this->checker([])->check(['name' => 'example.test', 'bounce_domain' => 'bounces.other.test'], []);
        $this->assertSame('warn', array_values(array_filter($out, fn($r) => $r->name === 'alignment'))[0]->status);
        $out = $this->checker([])->check(['name' => 'example.test', 'bounce_domain' => 'notexample.test'], []);
        $this->assertSame('warn', array_values(array_filter($out, fn($r) => $r->name === 'alignment'))[0]->status);
    }

    public function test_no_key_generated_is_a_dkim_fail(): void
    {
        $this->assertSame('fail', $this->results([], [])['dkim']->status);
    }

    public function test_resolver_follows_a_cname_only_answer_and_joins_nothing_it_should_not(): void
    {
        $dns = (new FakeZone(['a.test' => ['CNAME' => ['b.test.']], 'b.test' => ['TXT' => ['hello']]]))->resolver();
        $this->assertSame(['status' => 'ok', 'records' => ['hello']], $dns->query('A.test.', 'txt'));
        $this->assertSame('nxdomain', $dns->query('nope.test', 'TXT')['status']);
    }

    public function test_ip_in_net(): void
    {
        $this->assertTrue(DomainChecker::ipInNet('192.0.2.10', '192.0.2.0/24'));
        $this->assertFalse(DomainChecker::ipInNet('192.0.3.10', '192.0.2.0/24'));
        $this->assertTrue(DomainChecker::ipInNet('2001:db8::5', '2001:db8::/32'));
        $this->assertFalse(DomainChecker::ipInNet('2001:db8::5', '192.0.2.0/24'));
    }
}
