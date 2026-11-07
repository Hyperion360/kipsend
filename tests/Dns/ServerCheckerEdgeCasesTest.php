<?php // tests/Dns/ServerCheckerEdgeCasesTest.php
namespace App\Tests\Dns;

use App\Dns\{CheckResult, ServerChecker};
use PHPUnit\Framework\TestCase;

/** Reverse and forward DNS shapes, the port 25 probe order, and the real socket probe against a loopback listener. */
final class ServerCheckerEdgeCasesTest extends TestCase
{
    private const IP = '192.0.2.10';
    private const HELO = 'mail.sender.test';

    /** @return array<string, CheckResult> */
    private function checks(array $zone, string $ip = self::IP, array $hosts = ['p:25'], ?callable $probe = null): array
    {
        $c = new ServerChecker((new FakeZone($zone))->resolver(), $ip, self::HELO, $hosts, $probe ?? fn() => true);
        $out = [];
        foreach ($c->check() as $r) $out[$r->name] = $r;
        return $out;
    }

    public function test_three_checks_come_back_in_a_fixed_order(): void
    {
        $c = new ServerChecker((new FakeZone([]))->resolver(), self::IP, self::HELO, ['p:25'], fn() => true);
        $this->assertSame(['ptr', 'forward_dns', 'port25'], array_map(fn($r) => $r->name, $c->check()));
    }

    public function test_ptr_ignores_case_and_a_trailing_dot_and_accepts_any_of_several_names(): void
    {
        $arpa = '10.2.0.192.in-addr.arpa';
        $this->assertSame('pass', $this->checks([$arpa => ['PTR' => ['MAIL.Sender.Test.']]])['ptr']->status);
        $this->assertSame('pass', $this->checks([$arpa => ['PTR' => ['old.sender.test.', 'mail.sender.test.']]])['ptr']->status);
        $wrong = $this->checks([$arpa => ['PTR' => ['old.sender.test.', 'other.test.']]])['ptr'];
        $this->assertSame('fail', $wrong->status);
        $this->assertStringContainsString('is old.sender.test, not mail.sender.test', $wrong->message);
    }

    public function test_ptr_missing_nxdomain_and_lookup_trouble_are_three_different_answers(): void
    {
        $this->assertStringContainsString('no reverse DNS', $this->checks([])['ptr']->message);
        $this->assertSame('fail', $this->checks(['10.2.0.192.in-addr.arpa' => ['TXT' => ['x']]])['ptr']->status);
        foreach (['timeout', 'error'] as $why) {
            $this->assertSame('unknown', $this->checks(['10.2.0.192.in-addr.arpa' => ['PTR' => $why]])['ptr']->status);
        }
    }

    public function test_an_ipv6_server_is_looked_up_under_ip6_arpa_and_aaaa(): void
    {
        $arpa = '0.1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa';
        $zone = [$arpa => ['PTR' => [self::HELO . '.']], self::HELO => ['AAAA' => ['2001:0DB8::0010']]];
        $r = $this->checks($zone, '2001:db8::10');
        $this->assertSame(['pass', 'pass'], [$r['ptr']->status, $r['forward_dns']->status]);

        $wrong = $this->checks([self::HELO => ['A' => [self::IP]]], '2001:db8::10')['forward_dns'];
        $this->assertSame('fail', $wrong->status);
        $this->assertStringContainsString('no AAAA record', $wrong->message);
        $this->assertSame(self::HELO . '. AAAA 2001:db8::10', $wrong->expected);
    }

    public function test_forward_dns_passes_when_any_record_matches_and_names_the_first_wrong_one_otherwise(): void
    {
        $this->assertSame('pass', $this->checks([self::HELO => ['A' => ['198.51.100.1', self::IP]]])['forward_dns']->status);
        $wrong = $this->checks([self::HELO => ['A' => ['198.51.100.1', '198.51.100.2']]])['forward_dns'];
        $this->assertSame('fail', $wrong->status);
        $this->assertStringContainsString('resolves to 198.51.100.1, not to ' . self::IP, $wrong->message);
        $this->assertSame(self::HELO . '. A ' . self::IP, $wrong->expected);
        $this->assertStringContainsString('no A record', $this->checks([])['forward_dns']->message);
        $this->assertSame('unknown', $this->checks([self::HELO => ['A' => 'timeout']])['forward_dns']->status);
    }

    public function test_forward_dns_follows_a_cname(): void
    {
        $zone = [self::HELO => ['CNAME' => ['host1.sender.test.']], 'host1.sender.test' => ['A' => [self::IP]]];
        $this->assertSame('pass', $this->checks($zone)['forward_dns']->status);
    }

    public function test_port_25_tries_each_target_in_order_and_stops_at_the_first_that_answers(): void
    {
        $tried = [];
        $probe = function (string $h, int $p, float $t) use (&$tried): bool { $tried[] = [$h, $p, $t]; return $h === 'b.test'; };
        $r = $this->checks([], self::IP, ['a.test:25', 'b.test:2525', 'c.test:25'], $probe)['port25'];
        $this->assertSame('pass', $r->status);
        $this->assertStringContainsString('reached b.test', $r->message);
        $this->assertSame([['a.test', 25, 5.0], ['b.test', 2525, 5.0]], $tried);
    }

    public function test_a_target_without_a_port_means_25_and_no_targets_means_failure(): void
    {
        $seen = [];
        $this->checks([], self::IP, ['bare.test'], function ($h, $p) use (&$seen) { $seen[] = "$h:$p"; return false; });
        $this->assertSame(['bare.test:25'], $seen);
        $none = $this->checks([], self::IP, [], fn() => true)['port25'];
        $this->assertSame('fail', $none->status);
        $this->assertStringContainsString('cannot connect out on port 25', $none->message);
    }

    public function test_the_default_probe_target_is_a_public_mail_host_on_25(): void
    {
        $this->assertSame(['gmail-smtp-in.l.google.com:25'], ServerChecker::DEFAULT_PROBES);
    }

    public function test_the_real_probe_reaches_a_listening_socket_and_fails_on_a_closed_port(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, $errstr);
        $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        $c = new ServerChecker((new FakeZone([]))->resolver(), self::IP, self::HELO, ["127.0.0.1:$port"]);
        $this->assertSame('pass', $c->check()[2]->status);
        fclose($server);

        $closed = new ServerChecker((new FakeZone([]))->resolver(), self::IP, self::HELO, ["127.0.0.1:$port"]);
        $this->assertSame('fail', $closed->check()[2]->status, 'nothing listens on that port any more');
    }
}
