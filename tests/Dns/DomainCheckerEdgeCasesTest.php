<?php // tests/Dns/DomainCheckerEdgeCasesTest.php
namespace App\Tests\Dns;

use App\Dns\{CheckResult, DomainChecker};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** SPF walking limits and term variants, DKIM/DMARC record shapes, bounce MX, and address-in-network maths. */
final class DomainCheckerEdgeCasesTest extends TestCase
{
    private const IP = '192.0.2.10';
    private const KEY = 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAabcdef';

    private function checker(array $zone, string $ip = self::IP): DomainChecker
    {
        return new DomainChecker((new FakeZone($zone))->resolver(), $ip, 'mail.sender.test');
    }

    /** @return array<string, CheckResult> */
    private function results(array $zone, ?array $keys = null, string $ip = self::IP, string $bounce = 'bounces.example.test'): array
    {
        $keys ??= [['selector' => 'ks1', 'public_key' => self::KEY, 'status' => 'active']];
        $out = [];
        foreach ($this->checker($zone, $ip)->check(['name' => 'Example.Test', 'bounce_domain' => $bounce], $keys) as $r) $out[$r->name] = $r;
        return $out;
    }

    private function spf(string $record, array $more = [], string $ip = self::IP): CheckResult
    {
        return $this->results(array_replace_recursive($more, ['example.test' => ['TXT' => [$record]]]), null, $ip)['spf'];
    }

    // ---- SPF: term variants ----

    /** @return array<string, array{string, string}> */
    public static function spfRecords(): array
    {
        return [
            'exact ip4 with -all' => ['v=spf1 ip4:192.0.2.10 -all', 'pass'],
            'ip4 with /32' => ['v=spf1 ip4:192.0.2.10/32 -all', 'pass'],
            'ip4 network' => ['v=spf1 ip4:192.0.2.0/24 -all', 'pass'],
            'ip4 network, softfail' => ['v=spf1 ip4:192.0.2.0/24 ~all', 'pass'],
            'ip4 /28 edge low' => ['v=spf1 ip4:192.0.2.0/28 -all', 'pass'],
            'ip4 /29 does not reach .10' => ['v=spf1 ip4:192.0.2.0/29 -all', 'fail'],
            'a different address' => ['v=spf1 ip4:192.0.2.11 -all', 'fail'],
            'explicit plus qualifier' => ['v=spf1 +ip4:192.0.2.10 -all', 'pass'],
            'a minus qualifier on our ip denies' => ['v=spf1 -ip4:192.0.2.10 -all', 'fail'],
            'a tilde qualifier on our ip does not allow' => ['v=spf1 ~ip4:192.0.2.10 -all', 'fail'],
            'a question qualifier does not allow' => ['v=spf1 ?ip4:192.0.2.10 -all', 'fail'],
            'upper case record' => ['V=SPF1 IP4:192.0.2.10 -ALL', 'pass'],
            'extra spaces' => ["v=spf1   ip4:192.0.2.10    -all", 'pass'],
            'plus all is too open to count as a policy' => ['v=spf1 ip4:192.0.2.10 +all', 'warn'],
            'bare all is plus all' => ['v=spf1 ip4:192.0.2.10 all', 'warn'],
            'question all' => ['v=spf1 ip4:192.0.2.10 ?all', 'warn'],
            'no all term' => ['v=spf1 ip4:192.0.2.10', 'warn'],
            'ip6 term is ignored for an ip4 server' => ['v=spf1 ip6:2001:db8::/32 -all', 'fail'],
            'an ip4 term with no argument is ignored' => ['v=spf1 ip4 ip4:192.0.2.10 -all', 'pass'],
            'an unknown mechanism is ignored' => ['v=spf1 foo:bar ip4:192.0.2.10 -all', 'pass'],
            'an exp modifier is ignored' => ['v=spf1 ip4:192.0.2.10 exp=why.example.test -all', 'pass'],
            'nothing but -all' => ['v=spf1 -all', 'fail'],
        ];
    }

    #[DataProvider('spfRecords')]
    public function test_spf_verdicts_for_term_variants(string $record, string $status): void
    {
        $this->assertSame($status, $this->spf($record)->status, $record);
    }

    public function test_a_failing_spf_suggests_the_record_with_our_address_added_up_front(): void
    {
        $r = $this->spf('v=spf1 ip4:198.51.100.1 -all');
        $this->assertSame('v=spf1 ip4:192.0.2.10 ip4:198.51.100.1 -all', $r->expected);
    }

    public function test_an_ipv6_server_is_suggested_as_an_ip6_term(): void
    {
        $r = $this->spf('v=spf1 ip4:198.51.100.1 -all', [], '2001:db8::10');
        $this->assertSame('v=spf1 ip6:2001:db8::10 ip4:198.51.100.1 -all', $r->expected);
    }

    public function test_an_unwalkable_include_is_unknown_not_fail(): void
    {
        $r = $this->spf('v=spf1 include:slow.test -all', ['slow.test' => ['TXT' => 'timeout']]);
        $this->assertSame('unknown', $r->status);
    }

    public function test_a_found_address_wins_over_a_later_failing_lookup(): void
    {
        $r = $this->spf('v=spf1 ip4:192.0.2.10 include:slow.test -all', ['slow.test' => ['TXT' => 'timeout']]);
        $this->assertSame('pass', $r->status);
    }

    public function test_an_include_without_an_spf_record_is_a_warning_naming_it(): void
    {
        $r = $this->spf('v=spf1 ip4:192.0.2.10 include:gone.test -all', ['gone.test' => ['TXT' => ['hello']]]);
        $this->assertSame('warn', $r->status);
        $this->assertStringContainsString('gone.test', $r->message);
    }

    public function test_a_negative_include_does_not_deny_the_outer_record(): void
    {
        $zone = ['other.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']]];
        $this->assertSame('fail', $this->spf('v=spf1 -include:other.test -all', $zone)->status, 'a minus qualifier never authorizes');
        $this->assertSame('pass', $this->spf('v=spf1 include:other.test -all', $zone)->status);
        $this->assertSame('pass', $this->spf('v=spf1 include:Other.Test -all', $zone)->status, 'host names are case-folded');
    }

    public function test_the_sub_records_own_all_is_not_the_outer_policy(): void
    {
        $zone = ['other.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']]];
        $r = $this->spf('v=spf1 include:other.test', $zone);
        $this->assertSame('warn', $r->status, 'the outer record still has no all term');
    }

    public function test_redirect_supplies_the_policy_and_the_address(): void
    {
        $zone = ['spf.shared.test' => ['TXT' => ['v=spf1 ip4:192.0.2.0/24 -all']]];
        $this->assertSame('pass', $this->spf('v=spf1 redirect=spf.shared.test', $zone)->status);
        $this->assertSame('pass', $this->spf('v=spf1 -all redirect=spf.shared.test', $zone)->status, 'an explicit all wins as the policy, the redirect still contributes the address');
        $this->assertSame('fail', $this->spf('v=spf1 redirect', $zone)->status, 'a redirect with no target does nothing');
    }

    public function test_a_redirect_to_a_missing_record_is_a_warning(): void
    {
        $r = $this->spf('v=spf1 ip4:192.0.2.10 redirect=nowhere.test', ['nowhere.test' => ['TXT' => ['x']]]);
        $this->assertSame('warn', $r->status);
    }

    // ---- SPF: a / mx / ptr / exists ----

    public function test_a_mechanism_uses_the_domain_by_default_or_a_named_host_and_an_optional_prefix(): void
    {
        $this->assertSame('pass', $this->spf('v=spf1 a -all', ['example.test' => ['A' => [self::IP]]])->status);
        $this->assertSame('pass', $this->spf('v=spf1 a:mail.sender.test -all', ['mail.sender.test' => ['A' => [self::IP]]])->status);
        $this->assertSame('pass', $this->spf('v=spf1 a:h.test/24 -all', ['h.test' => ['A' => ['192.0.2.200']]])->status, 'the prefix widens the match');
        $this->assertSame('fail', $this->spf('v=spf1 a:h.test -all', ['h.test' => ['A' => ['192.0.2.200']]])->status);
        $this->assertSame('pass', $this->spf('v=spf1 a/24 -all', ['example.test' => ['A' => ['192.0.2.77']]])->status, 'a prefix with no host');
    }

    public function test_a_lookup_that_times_out_is_unknown_unless_another_term_already_matched(): void
    {
        $this->assertSame('unknown', $this->spf('v=spf1 a:h.test -all', ['h.test' => ['A' => 'timeout']])->status);
        $this->assertSame('pass', $this->spf('v=spf1 ip4:192.0.2.10 a:h.test -all', ['h.test' => ['A' => 'timeout']])->status);
    }

    public function test_mx_mechanism_resolves_each_exchange_and_reads_only_the_first_ten(): void
    {
        $zone = ['example.test' => ['MX' => ['10 mx1.test.', '20 mx2.test.']], 'mx1.test' => ['A' => ['198.51.100.1']], 'mx2.test' => ['A' => [self::IP]]];
        $this->assertSame('pass', $this->spf('v=spf1 mx -all', $zone)->status);

        $many = [];
        $hosts = [];
        for ($i = 1; $i <= 11; $i++) { $many[] = "10 m$i.test."; $hosts["m$i.test"] = ['A' => [$i === 11 ? self::IP : '198.51.100.1']]; }
        $this->assertSame('fail', $this->spf('v=spf1 mx -all', ['example.test' => ['MX' => $many]] + $hosts)->status, 'the eleventh exchange is never looked at');
        $hosts['m10.test'] = ['A' => [self::IP]];
        $this->assertSame('pass', $this->spf('v=spf1 mx -all', ['example.test' => ['MX' => $many]] + $hosts)->status, 'the tenth is');
    }

    public function test_mx_lookup_trouble_is_unknown_and_a_server_ip6_uses_aaaa(): void
    {
        $this->assertSame('unknown', $this->spf('v=spf1 mx -all', ['example.test' => ['MX' => 'error']])->status);
        $r = $this->spf('v=spf1 a -all', ['example.test' => ['A' => ['192.0.2.10'], 'AAAA' => ['2001:db8::10']]], '2001:db8::10');
        $this->assertSame('pass', $r->status);
        $r = $this->spf('v=spf1 ip6:2001:db8::/32 -all', [], '2001:db8::10');
        $this->assertSame('pass', $r->status);
        $this->assertSame('fail', $this->spf('v=spf1 ip6:2001:db9::/32 -all', [], '2001:db8::10')->status);
    }

    public function test_ptr_and_exists_count_toward_the_limit_but_never_authorize(): void
    {
        $this->assertSame('fail', $this->spf('v=spf1 ptr exists:%{i}.x.test -all')->status);
        $terms = implode(' ', array_fill(0, 11, 'exists:x.test'));
        $this->assertSame('warn', $this->spf("v=spf1 ip4:192.0.2.10 $terms -all")->status);
    }

    // ---- SPF: the ten-lookup limit and depth limit ----

    public function test_ten_lookups_pass_and_eleven_warn(): void
    {
        $ten = implode(' ', array_fill(0, 10, 'exists:x.test'));
        $eleven = implode(' ', array_fill(0, 11, 'exists:x.test'));
        $this->assertSame('pass', $this->spf("v=spf1 ip4:192.0.2.10 $ten -all")->status);
        $r = $this->spf("v=spf1 ip4:192.0.2.10 $eleven -all");
        $this->assertSame('warn', $r->status);
        $this->assertStringContainsString('11 DNS lookups', $r->message);
    }

    public function test_lookups_in_nested_includes_are_added_up(): void
    {
        $zone = [
            'a.test' => ['TXT' => ['v=spf1 ' . implode(' ', array_fill(0, 5, 'exists:x.test')) . ' include:b.test -all']],
            'b.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 ' . implode(' ', array_fill(0, 5, 'exists:x.test')) . ' -all']],
        ];
        $r = $this->spf('v=spf1 include:a.test -all', $zone);
        $this->assertSame('warn', $r->status, '1 + 5 + 1 + 5 = 12 lookups');
        $this->assertStringContainsString('12 DNS lookups', $r->message);
    }

    public function test_an_include_loop_is_cut_and_still_answered(): void
    {
        $zone = [
            'a.test' => ['TXT' => ['v=spf1 include:b.test -all']],
            'b.test' => ['TXT' => ['v=spf1 include:a.test ip4:192.0.2.10 -all']],
        ];
        $this->assertSame('pass', $this->spf('v=spf1 include:a.test -all', $zone)->status);
        $self = ['example.test' => ['TXT' => ['v=spf1 include:example.test ip4:192.0.2.10 -all']]];
        $this->assertSame('pass', $this->results($self)['spf']->status);
    }

    public function test_a_very_deep_chain_stops_at_the_depth_limit_with_a_warning(): void
    {
        $zone = [];
        for ($i = 1; $i <= 14; $i++) $zone["c$i.test"] = ['TXT' => ['v=spf1 include:c' . ($i + 1) . '.test -all']];
        $zone['c15.test'] = ['TXT' => ['v=spf1 -all']];
        $r = $this->spf('v=spf1 ip4:192.0.2.10 include:c1.test -all', $zone);
        $this->assertSame('warn', $r->status);
        $this->assertStringContainsString('lookups', $r->message);
    }

    // ---- SPF: record selection ----

    public function test_a_record_that_only_looks_like_spf_is_not_one(): void
    {
        foreach (['v=spf10 -all', 'xv=spf1 -all', 'spf1 -all', 'v=spf2 -all', ''] as $txt) {
            $this->assertSame('fail', $this->spf($txt)->status);
            $this->assertStringContainsString('no SPF record', $this->spf($txt)->message, $txt);
        }
    }

    public function test_a_bare_v_spf1_record_is_a_record_with_no_permission(): void
    {
        $this->assertSame('fail', $this->spf('v=spf1')->status);
    }

    public function test_two_spf_records_fail_with_a_merged_suggestion_that_drops_old_all_terms(): void
    {
        $zone = ['example.test' => ['TXT' => ['v=spf1 include:a.test -all', 'v=spf1 ip4:198.51.100.1 include:a.test ~all', 'unrelated']]];
        $r = $this->results($zone)['spf'];
        $this->assertSame('fail', $r->status);
        $this->assertStringContainsString('2 SPF records', $r->message);
        $this->assertSame('v=spf1 ip4:192.0.2.10 include:a.test ip4:198.51.100.1 ~all', $r->expected, 'terms de-duplicated, ours first, one fresh ~all');
    }

    public function test_two_records_that_already_list_our_address_do_not_add_it_twice(): void
    {
        $zone = ['example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all', 'v=spf1 mx -all']]];
        $this->assertSame('v=spf1 ip4:192.0.2.10 mx ~all', $this->results($zone)['spf']->expected);
    }

    public function test_the_bounce_domain_gets_its_own_spf_verdict(): void
    {
        $r = $this->results(['example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']], 'bounces.example.test' => ['TXT' => ['v=spf1 -all']]]);
        $this->assertSame('pass', $r['spf']->status);
        $this->assertSame('fail', $r['spf_bounce']->status);
        $this->assertStringContainsString('bounces.example.test', $r['spf_bounce']->message);
    }

    // ---- DKIM ----

    public function test_a_revoked_empty_key_is_called_out(): void
    {
        $r = $this->results(['ks1._domainkey.example.test' => ['TXT' => ['v=DKIM1; k=rsa; p=']]])['dkim'];
        $this->assertSame('fail', $r->status);
        $this->assertStringContainsString('empty key', $r->message);
    }

    public function test_a_record_with_a_key_but_no_version_tag_still_counts_and_a_version_without_a_key_is_a_different_record(): void
    {
        $this->assertSame('pass', $this->results(['ks1._domainkey.example.test' => ['TXT' => ['p=' . self::KEY]]])['dkim']->status);
        $this->assertSame('pass', $this->results(['ks1._domainkey.example.test' => ['TXT' => ['V=dkim1; P=' . self::KEY]]])['dkim']->status, 'tag names and the version are case-insensitive');
        $r = $this->results(['ks1._domainkey.example.test' => ['TXT' => ['v=DKIM1; k=rsa']]])['dkim'];
        $this->assertSame('fail', $r->status);
        $this->assertStringContainsString('empty key', $r->message);
        $this->assertStringContainsString('No DKIM record', $this->results(['ks1._domainkey.example.test' => ['TXT' => ['hello world']]])['dkim']->message);
    }

    public function test_with_two_published_records_any_matching_key_passes_and_the_first_tag_wins_within_one(): void
    {
        $two = ['ks1._domainkey.example.test' => ['TXT' => ['v=DKIM1; p=OLD', 'v=DKIM1; p=' . self::KEY]]];
        $this->assertSame('pass', $this->results($two)['dkim']->status);
        $dup = ['ks1._domainkey.example.test' => ['TXT' => ['v=DKIM1; p=OLD; p=' . self::KEY]]];
        $this->assertSame('fail', $this->results($dup)['dkim']->status);
    }

    public function test_dkim_lookup_trouble_is_unknown(): void
    {
        foreach (['timeout', 'error'] as $why) {
            $this->assertSame('unknown', $this->results(['ks1._domainkey.example.test' => ['TXT' => $why]])['dkim']->status);
        }
    }

    public function test_with_no_keys_the_message_says_how_to_generate_one(): void
    {
        $r = $this->results([], [])['dkim'];
        $this->assertSame('fail', $r->status);
        $this->assertSame('Run: kipsend dkim:generate example.test', $r->expected);
    }

    public function test_a_pending_key_is_the_main_check_until_one_is_active_then_it_becomes_the_next_check(): void
    {
        $pending = ['selector' => 'ks2', 'public_key' => 'NEWKEY', 'status' => 'pending'];
        $active = ['selector' => 'ks1', 'public_key' => self::KEY, 'status' => 'active'];
        $retired = ['selector' => 'ks0', 'public_key' => 'OLD', 'status' => 'retired'];
        $zone = ['ks2._domainkey.example.test' => ['TXT' => ['v=DKIM1; p=NEWKEY']], 'ks1._domainkey.example.test' => ['TXT' => ['v=DKIM1; p=' . self::KEY]]];

        $first = $this->results($zone, [$pending]);
        $this->assertSame('pass', $first['dkim']->status);
        $this->assertArrayNotHasKey('dkim_next', $first);

        $rotating = $this->results($zone, [$retired, $active, $pending]);
        $this->assertSame('pass', $rotating['dkim']->status);
        $this->assertSame('pass', $rotating['dkim_next']->status);
        $this->assertStringContainsString('ks2._domainkey.example.test', $rotating['dkim_next']->message);

        $this->assertArrayNotHasKey('dkim_next', $this->results($zone, [$retired, $active]));
        $this->assertSame('fail', $this->results($zone, [$retired])['dkim']->status, 'a retired key alone is no key');
    }

    // ---- DMARC and alignment ----

    /** @return array<string, array{list<string>, string}> */
    public static function dmarcRecords(): array
    {
        return [
            'none' => [['v=DMARC1; p=none'], 'warn'],
            'quarantine' => [['v=DMARC1; p=quarantine'], 'pass'],
            'reject, spaced and upper case' => [['V=DMARC1 ;  P=REJECT ; pct=50'], 'pass'],
            'no p tag' => [['v=DMARC1; rua=mailto:a@example.test'], 'warn'],
            'empty p tag' => [['v=DMARC1; p='], 'warn'],
            'wrong version' => [['v=DMARC2; p=reject'], 'warn'],
            'not dmarc at all' => [['hello'], 'warn'],
            'an unknown policy value does not pass' => [['v=DMARC1; p=bogus'], 'warn'],
            'none is not rescued by sp=reject' => [['v=DMARC1; p=none; sp=reject'], 'warn'],
        ];
    }

    #[DataProvider('dmarcRecords')]
    public function test_dmarc_verdicts(array $txt, string $status): void
    {
        $this->assertSame($status, $this->results(['_dmarc.example.test' => ['TXT' => $txt]])['dmarc']->status);
    }

    public function test_a_dmarc_in_monitor_mode_suggests_the_stricter_policy_keeping_the_rest(): void
    {
        $r = $this->results(['_dmarc.example.test' => ['TXT' => ['v=DMARC1; p=NONE; rua=mailto:x@example.test']]])['dmarc'];
        $this->assertSame('v=DMARC1; p=quarantine; rua=mailto:x@example.test', $r->expected);
    }

    public function test_a_missing_dmarc_suggests_a_starter_record_and_a_failed_lookup_is_unknown(): void
    {
        $this->assertSame('v=DMARC1; p=none; rua=mailto:dmarc@bounces.example.test', $this->results([])['dmarc']->expected);
        $this->assertSame('unknown', $this->results(['_dmarc.example.test' => ['TXT' => 'timeout']])['dmarc']->status);
    }

    /** @return array<string, array{string, string}> */
    public static function bounceDomains(): array
    {
        return [
            'the same name' => ['example.test', 'pass'],
            'a subdomain' => ['bounces.example.test', 'pass'],
            'a deeper subdomain' => ['a.b.example.test', 'pass'],
            'upper case is folded' => ['BOUNCES.EXAMPLE.TEST', 'pass'],
            'a lookalike suffix' => ['notexample.test', 'warn'],
            'a parent domain' => ['test', 'warn'],
            'a sibling' => ['bounces.other.test', 'warn'],
        ];
    }

    #[DataProvider('bounceDomains')]
    public function test_alignment_is_relaxed_on_a_dot_boundary(string $bounce, string $status): void
    {
        $this->assertSame($status, $this->results([], null, self::IP, $bounce)['alignment']->status);
    }

    // ---- Bounce MX ----

    public function test_bounce_mx_verdicts(): void
    {
        $ok = ['bounces.example.test' => ['MX' => ['10 mail.sender.test.']], 'mail.sender.test' => ['A' => [self::IP]]];
        $this->assertSame('pass', $this->results($ok)['bounce_mx']->status);
        $caps = ['bounces.example.test' => ['MX' => ['5 MAIL.Sender.Test']]] + $ok;
        $this->assertSame('pass', $this->results($caps)['bounce_mx']->status, 'case and a missing trailing dot do not matter');

        $none = $this->results(['bounces.example.test' => ['TXT' => ['x']]])['bounce_mx'];
        $this->assertSame('fail', $none->status);
        $this->assertSame('bounces.example.test. MX 10 mail.sender.test.', $none->expected);

        $elsewhere = $this->results(['bounces.example.test' => ['MX' => ['10 other.test.']]] + $ok)['bounce_mx'];
        $this->assertStringContainsString('points to other.test', $elsewhere->message);

        $second = ['bounces.example.test' => ['MX' => ['10 other.test.', '20 mail.sender.test.']]] + $ok;
        $this->assertSame('pass', $this->results($second)['bounce_mx']->status, 'any listed exchange may be ours');
    }

    public function test_bounce_mx_requires_the_server_name_to_resolve_to_the_server(): void
    {
        $mx = ['bounces.example.test' => ['MX' => ['10 mail.sender.test.']]];
        $wrong = $this->results($mx + ['mail.sender.test' => ['A' => ['198.51.100.1']]])['bounce_mx'];
        $this->assertSame('fail', $wrong->status);
        $this->assertSame('mail.sender.test. A 192.0.2.10', $wrong->expected);
        $this->assertSame('fail', $this->results($mx)['bounce_mx']->status, 'no address record at all');
        $this->assertSame('unknown', $this->results($mx + ['mail.sender.test' => ['A' => 'timeout']])['bounce_mx']->status);
        $this->assertSame('unknown', $this->results(['bounces.example.test' => ['MX' => 'timeout']])['bounce_mx']->status);
    }

    public function test_bounce_mx_for_an_ipv6_server_looks_up_aaaa_and_compares_normalised_text(): void
    {
        $zone = ['bounces.example.test' => ['MX' => ['10 mail.sender.test.']], 'mail.sender.test' => ['AAAA' => ['2001:0db8:0000:0000:0000:0000:0000:0010']]];
        $this->assertSame('pass', $this->results($zone, null, '2001:db8::10')['bounce_mx']->status);
        $zone['mail.sender.test'] = ['A' => ['192.0.2.10']];
        $r = $this->results($zone, null, '2001:db8::10')['bounce_mx'];
        $this->assertSame('fail', $r->status);
        $this->assertSame('mail.sender.test. AAAA 2001:db8::10', $r->expected);
    }

    // ---- ipInNet ----

    /** @return array<string, array{string, string, bool}> */
    public static function nets(): array
    {
        return [
            'same address, no prefix' => ['192.0.2.10', '192.0.2.10', true],
            'different address, no prefix' => ['192.0.2.10', '192.0.2.11', false],
            '/32 is exact' => ['192.0.2.10', '192.0.2.10/32', true],
            '/32 other' => ['192.0.2.10', '192.0.2.11/32', false],
            '/0 is everything' => ['192.0.2.10', '10.0.0.0/0', true],
            '/8 on a byte boundary' => ['10.200.1.1', '10.0.0.0/8', true],
            '/8 miss' => ['11.0.0.1', '10.0.0.0/8', false],
            '/25 low half' => ['192.0.2.100', '192.0.2.0/25', true],
            '/25 high half' => ['192.0.2.200', '192.0.2.0/25', false],
            '/31 pair' => ['192.0.2.11', '192.0.2.10/31', true],
            '/31 outside' => ['192.0.2.12', '192.0.2.10/31', false],
            'a prefix over 32 is treated as 32' => ['192.0.2.10', '192.0.2.10/99', true],
            'a prefix over 32 does not match a neighbour' => ['192.0.2.10', '192.0.2.11/99', false],
            'ip6 /64 hit' => ['2001:db8::1', '2001:db8::/64', true],
            'ip6 /64 miss' => ['2001:db8:0:1::1', '2001:db8::/64', false],
            'ip6 /127 pair' => ['2001:db8::1', '2001:db8::/127', true],
            'ip6 /128' => ['2001:db8::1', '2001:db8::1/128', true],
            'ip6 /129 clamps' => ['2001:db8::1', '2001:db8::1/129', true],
            'ip6 text forms are equal' => ['2001:0db8:0:0:0:0:0:1', '2001:db8::1', true],
            'ip6 /0 is everything' => ['2001:db8::1', '::/0', true],
            'ip6 /23 last address in' => ['2001:1ff:ffff::1', '2001::/23', true],
            'ip6 /23 first address out' => ['2001:200::', '2001::/23', false],
            'ip4 /0 does not cover ip6' => ['2001:db8::1', '0.0.0.0/0', false],
            'ip6 /0 does not cover ip4' => ['192.0.2.10', '::/0', false],
            'ip4 vs ip6 never match' => ['192.0.2.10', '2001:db8::/32', false],
            'ip6 vs ip4 never match' => ['2001:db8::1', '192.0.2.0/24', false],
            'garbage address' => ['192.0.2.10', 'not-an-ip/24', false],
            'garbage ip' => ['nope', '192.0.2.0/24', false],
            'empty net' => ['192.0.2.10', '', false],
        ];
    }

    #[DataProvider('nets')]
    public function test_ip_in_net(string $ip, string $net, bool $in): void
    {
        $this->assertSame($in, DomainChecker::ipInNet($ip, $net), "$ip in $net");
    }
}
