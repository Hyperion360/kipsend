<?php // tests/Dns/ServerCheckerTest.php
namespace App\Tests\Dns;

use App\Dns\ServerChecker;
use PHPUnit\Framework\TestCase;

final class ServerCheckerTest extends TestCase
{
    /** @return array<string, string> check name => status */
    private function results(array $zone, bool $port25 = true): array
    {
        $probe = fn(string $h, int $p, float $t) => $port25;
        $c = new ServerChecker((new FakeZone($zone))->resolver(), '192.0.2.10', 'mail.sender.test', ['probe.test:25'], $probe);
        $out = [];
        foreach ($c->check() as $r) $out[$r->name] = $r;
        return $out;
    }

    private const GOOD = ['10.2.0.192.in-addr.arpa' => ['PTR' => ['mail.sender.test.']], 'mail.sender.test' => ['A' => ['192.0.2.10']]];

    public function test_all_good(): void
    {
        $r = $this->results(self::GOOD);
        $this->assertSame(['pass', 'pass', 'pass'], array_map(fn($x) => $x->status, array_values($r)));
    }

    public function test_ptr_mismatch_and_missing(): void
    {
        $r = $this->results(['10.2.0.192.in-addr.arpa' => ['PTR' => ['static.provider.test.']]] + self::GOOD);
        $this->assertSame('fail', $r['ptr']->status);
        $this->assertStringContainsString('static.provider.test', $r['ptr']->message);
        $this->assertSame('fail', $this->results(['mail.sender.test' => ['A' => ['192.0.2.10']]])['ptr']->status);
    }

    public function test_forward_confirmation_failure(): void
    {
        $r = $this->results(['mail.sender.test' => ['A' => ['198.51.100.7']]] + self::GOOD);
        $this->assertSame('fail', $r['forward_dns']->status);
        $this->assertSame('mail.sender.test. A 192.0.2.10', $r['forward_dns']->expected);
    }

    public function test_port_25_blocked(): void
    {
        $r = $this->results(self::GOOD, false);
        $this->assertSame('fail', $r['port25']->status);
        $this->assertStringContainsString('port 25', $r['port25']->message);
    }

    public function test_a_relay_never_needs_port_25_and_does_not_probe_it(): void
    {
        foreach (['ses' => 'SES', 'acs' => 'Azure'] as $name => $who) {
            $probe = fn() => $this->fail('a relay server must not be probed on port 25');
            $c = new ServerChecker((new FakeZone(self::GOOD))->resolver(), '192.0.2.10', 'mail.sender.test', ['probe.test:25'], $probe, new \App\Provider\ProviderConfig($name));
            $r = $c->check()[2];
            $this->assertSame('port25', $r->name);
            $this->assertSame('pass', $r->status);
            $this->assertStringContainsString("Not needed with $who", $r->message);
        }
    }

    public function test_dns_timeout_is_unknown(): void
    {
        $r = $this->results(['10.2.0.192.in-addr.arpa' => ['PTR' => 'timeout']]);
        $this->assertSame('unknown', $r['ptr']->status);
    }
}
