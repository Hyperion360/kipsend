<?php // tests/Dns/AcsModeDnsTest.php
namespace App\Tests\Dns;

use App\Dns\{CheckRunner, DomainChecker, Records, ServerChecker};
use App\Provider\ProviderConfig;
use PHPUnit\Framework\TestCase;

/** The DNS checks and records in acs mode: Azure owns SPF and DKIM, DMARC is still ours, postfix and SES results are untouched. */
final class AcsModeDnsTest extends TestCase
{
    private const DOMAIN = ['name' => 'example.test', 'bounce_domain' => 'bounces.example.test'];
    private const KEY = 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAabcdef';
    private const KEYS = [['selector' => 'ks202611', 'public_key' => self::KEY, 'status' => 'active']];
    private const INCLUDE = 'include:spf.protection.outlook.com';

    private function rows(): array
    {
        $out = [];
        foreach (Records::for(self::DOMAIN, self::KEYS, '192.0.2.10', 'mail.sender.test',
            new ProviderConfig('acs', null, null, 'kipsend', 'https://kip.communication.azure.com')) as $r) {
            $out[$r['check']] = $r;
        }
        return $out;
    }

    private function checker(array $zone): DomainChecker
    {
        return new DomainChecker((new FakeZone($zone))->resolver(), '192.0.2.10', 'mail.sender.test',
            new ProviderConfig('acs', null, null, 'kipsend', 'https://kip.communication.azure.com'));
    }

    public function test_acs_records_are_relay_records_with_azure_values(): void
    {
        $r = $this->rows();
        $this->assertSame('v=spf1 ' . self::INCLUDE . ' ~all', $r['spf']['value']);
        $this->assertSame('Not needed with Azure', $r['bounce_mx']['value']);
        $this->assertSame('Not needed with Azure', $r['spf_bounce']['value']);
        $this->assertStringContainsString('Not needed with Azure', $r['ptr']['note']);
        $this->assertStringContainsString('Not needed with Azure', $r['dkim']['note']);
        $this->assertStringNotContainsString('ks202611._domainkey', $r['dkim']['host']);
    }

    public function test_dmarc_record_is_still_shown_in_acs_mode(): void
    {
        $r = $this->rows();
        $this->assertSame('v=DMARC1; p=none; rua=mailto:postmaster@example.test', $r['dmarc']['value']);
    }

    public function test_acs_checker_passes_bounce_checks_as_not_needed_even_with_empty_dns(): void
    {
        $c = $this->checker([]);
        $out = [];
        foreach ($c->check(self::DOMAIN, self::KEYS) as $x) $out[$x->name] = $x;
        foreach (['bounce_mx', 'spf_bounce'] as $n) {
            $this->assertSame('pass', $out[$n]->status, $n);
            $this->assertStringContainsString('Not needed with Azure', $out[$n]->message);
        }
    }

    public function test_acs_spf_passes_with_the_outlook_include_and_skips_the_own_ip_check(): void
    {
        $zone = ['example.test' => ['TXT' => ['v=spf1 ' . self::INCLUDE . ' ~all']],
            'spf.protection.outlook.com' => ['TXT' => ['v=spf1 ip4:207.46.4.0/24 -all']]];
        $out = [];
        foreach ($this->checker($zone)->check(self::DOMAIN, self::KEYS) as $x) $out[$x->name] = $x;
        $this->assertSame('pass', $out['spf']->status);
        $this->assertSame('pass', $out['dkim']->status);
        $this->assertStringContainsString('Not needed with Azure', $out['dkim']->message);
    }

    public function test_acs_spf_ignores_the_server_ip_and_fails_without_the_include(): void
    {
        $zone = ['example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']]];
        $out = [];
        foreach ($this->checker($zone)->check(self::DOMAIN, self::KEYS) as $x) $out[$x->name] = $x;
        $this->assertSame('fail', $out['spf']->status, 'our own IP no longer sends the mail in acs mode');
        $this->assertStringContainsString(self::INCLUDE, (string) $out['spf']->expected);
    }

    public function test_dmarc_check_is_unchanged_in_acs_mode(): void
    {
        $empty = [];
        $warn = [];
        foreach ($this->checker($empty)->check(self::DOMAIN, self::KEYS) as $x) { if ($x->name === 'dmarc') $warn = $x; }
        $this->assertSame('warn', $warn->status);
        $this->assertStringContainsString('No valid DMARC record', $warn->message);
    }

    public function test_check_runner_gate_is_unchanged(): void
    {
        $m = new \ReflectionClass(CheckRunner::class);
        $gate = $m->getConstant('GATE');
        $this->assertSame(['dkim', 'spf', 'spf_bounce', 'bounce_mx'], $gate);
    }

    public function test_acs_server_check_skips_reverse_dns(): void
    {
        $c = new ServerChecker((new FakeZone([]))->resolver(), '192.0.2.10', 'mail.sender.test', ['p:25'], fn() => true,
            new ProviderConfig('acs', null, null, 'kipsend', 'https://kip.communication.azure.com'));
        $out = [];
        foreach ($c->check() as $x) $out[$x->name] = $x;
        $this->assertSame('pass', $out['ptr']->status);
        $this->assertStringContainsString('Not needed with Azure', $out['ptr']->message);
    }
}
