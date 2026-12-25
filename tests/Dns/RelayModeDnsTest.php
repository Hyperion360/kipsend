<?php // tests/Dns/RelayModeDnsTest.php
namespace App\Tests\Dns;

use App\Dns\{DomainChecker, Records, ServerChecker};
use App\Provider\ProviderConfig;
use PHPUnit\Framework\TestCase;

final class RelayModeDnsTest extends TestCase
{
    private const DOMAIN = ['name' => 'example.test', 'bounce_domain' => 'bounces.example.test'];
    private const KEY = 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAabcdef';
    private const KEYS = [['selector' => 'ks202611', 'public_key' => self::KEY, 'status' => 'active']];

    /** @return array<string, array<string,mixed>> */
    private function rows(?ProviderConfig $p): array
    {
        $out = [];
        $rows = $p === null
            ? Records::for(self::DOMAIN, self::KEYS, '192.0.2.10', 'mail.sender.test')
            : Records::for(self::DOMAIN, self::KEYS, '192.0.2.10', 'mail.sender.test', $p);
        foreach ($rows as $r) $out[$r['check']] = $r;
        return $out;
    }

    public function test_default_config_records_are_unchanged(): void
    {
        $expected = [
            'forward_dns | mail.sender.test | A | 192.0.2.10',
            'ptr | 10.2.0.192.in-addr.arpa | PTR | mail.sender.test.',
            'dkim | ks202611._domainkey.example.test | TXT | v=DKIM1; k=rsa; p=' . self::KEY,
            'spf | example.test | TXT | v=spf1 ip4:192.0.2.10 -all',
            'dmarc | _dmarc.example.test | TXT | v=DMARC1; p=none; rua=mailto:dmarc@bounces.example.test',
            'bounce_mx | bounces.example.test | MX | 10 mail.sender.test.',
            'spf_bounce | bounces.example.test | TXT | v=spf1 ip4:192.0.2.10 -all',
        ];
        foreach ([null, new ProviderConfig()] as $p) {
            $rows = $p === null
                ? Records::for(self::DOMAIN, self::KEYS, '192.0.2.10', 'mail.sender.test')
                : Records::for(self::DOMAIN, self::KEYS, '192.0.2.10', 'mail.sender.test', $p);
            $this->assertSame($expected, array_map(fn($r) => "{$r['check']} | {$r['host']} | {$r['type']} | {$r['value']}", $rows));
        }
    }

    public function test_ses_marks_bounce_records_not_needed(): void
    {
        $r = $this->rows(new ProviderConfig('ses'));
        foreach (['bounce_mx', 'spf_bounce'] as $c) {
            $this->assertSame('Not needed with SES', $r[$c]['value']);
            $this->assertStringContainsString('Not needed with SES', $r[$c]['note']);
        }
    }

    public function test_ses_checker_passes_bounce_checks_as_not_needed_even_with_empty_dns(): void
    {
        $c = new DomainChecker((new FakeZone([]))->resolver(), '192.0.2.10', 'mail.sender.test', new ProviderConfig('ses'));
        $out = [];
        foreach ($c->check(self::DOMAIN, self::KEYS) as $x) $out[$x->name] = $x;
        foreach (['bounce_mx', 'spf_bounce'] as $n) {
            $this->assertSame('pass', $out[$n]->status);
            $this->assertStringContainsString('Not needed with SES', $out[$n]->message);
        }
    }

    public function test_ses_suggests_the_amazon_spf_include(): void
    {
        $r = $this->rows(new ProviderConfig('ses'));
        $this->assertSame('v=spf1 include:amazonses.com ~all', $r['spf']['value']);
        $this->assertSame('example.test', $r['spf']['host']);
    }

    public function test_ses_marks_ptr_and_opendkim_not_needed_and_points_at_easy_dkim(): void
    {
        $r = $this->rows(new ProviderConfig('ses'));
        $this->assertStringContainsString('Not needed with SES', $r['ptr']['note']);
        $this->assertStringContainsString('Not needed with SES', $r['dkim']['note']);
        $this->assertStringNotContainsString('ks202611._domainkey', $r['dkim']['host']);
        $this->assertStringContainsString('three Easy DKIM CNAME', $r['dkim']['note']);
    }

    public function test_ses_checker_looks_for_the_include_and_skips_local_dkim(): void
    {
        $zone = ['example.test' => ['TXT' => ['v=spf1 include:amazonses.com ~all']], 'amazonses.com' => ['TXT' => ['v=spf1 ip4:203.0.113.0/24 -all']]];
        $c = new DomainChecker((new FakeZone($zone))->resolver(), '192.0.2.10', 'mail.sender.test', new ProviderConfig('ses'));
        $out = [];
        foreach ($c->check(self::DOMAIN, self::KEYS) as $x) $out[$x->name] = $x;
        $this->assertSame('pass', $out['spf']->status);
        $this->assertSame('pass', $out['dkim']->status);
        $this->assertStringContainsString('Not needed with SES', $out['dkim']->message);
        $this->assertStringContainsString('Easy DKIM', $out['dkim']->message);
    }

    public function test_ses_checker_fails_spf_without_the_include_and_suggests_one(): void
    {
        $zone = ['example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']]];
        $c = new DomainChecker((new FakeZone($zone))->resolver(), '192.0.2.10', 'mail.sender.test', new ProviderConfig('ses'));
        $out = [];
        foreach ($c->check(self::DOMAIN, self::KEYS) as $x) $out[$x->name] = $x;
        $this->assertSame('fail', $out['spf']->status);
        $this->assertStringContainsString('include:amazonses.com', (string) $out['spf']->expected);
    }

    public function test_ses_server_check_skips_reverse_dns(): void
    {
        $c = new ServerChecker((new FakeZone([]))->resolver(), '192.0.2.10', 'mail.sender.test', ['p:25'], fn() => true, new ProviderConfig('ses'));
        $out = [];
        foreach ($c->check() as $x) $out[$x->name] = $x;
        $this->assertSame('pass', $out['ptr']->status);
        $this->assertStringContainsString('Not needed with SES', $out['ptr']->message);
    }
}
