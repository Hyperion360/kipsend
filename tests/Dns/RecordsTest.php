<?php // tests/Dns/RecordsTest.php
namespace App\Tests\Dns;
use App\Dns\{DkimKeys, Records};
use PHPUnit\Framework\TestCase;

final class RecordsTest extends TestCase
{
    private const DOMAIN = ['name' => 'Example.com', 'bounce_domain' => 'bounces.example.com'];

    /** @return array<string, array<string,mixed>> */
    private function byCheck(array $keys = [], string $ip = '192.0.2.10'): array
    {
        $out = [];
        foreach (Records::for(self::DOMAIN, $keys, $ip, 'mail.sender.test') as $r) $out[$r['check'] . ':' . $r['host']] = $r;
        return $out;
    }

    public function test_it_lists_every_record_the_checks_look_for(): void
    {
        $r = $this->byCheck();
        $this->assertSame('v=spf1 ip4:192.0.2.10 -all', $r['spf:example.com']['value']);
        $this->assertSame('MX', $r['bounce_mx:bounces.example.com']['type']);
        $this->assertSame('10 mail.sender.test.', $r['bounce_mx:bounces.example.com']['value']);
        $this->assertSame('v=spf1 ip4:192.0.2.10 -all', $r['spf_bounce:bounces.example.com']['value']);
        $this->assertStringStartsWith('v=DMARC1', $r['dmarc:_dmarc.example.com']['value']);
        $this->assertSame('192.0.2.10', $r['forward_dns:mail.sender.test']['value']);
        $this->assertSame('10.2.0.192.in-addr.arpa', Records::reverseName('192.0.2.10'));
    }

    public function test_reverse_names(): void
    {
        $this->assertSame('10.2.0.192.in-addr.arpa', Records::reverseName('192.0.2.10'));
        $this->assertStringEndsWith('.ip6.arpa', Records::reverseName('2001:db8::1'));
        $this->assertStringStartsWith('1.0.0.0.', Records::reverseName('2001:db8::1'));
    }

    public function test_dkim_current_and_pending_keys_get_their_own_selectors(): void
    {
        $pub = base64_encode(str_repeat('k', 300));
        $r = $this->byCheck([
            ['selector' => 'ks202601', 'public_key' => $pub, 'status' => 'active'],
            ['selector' => 'ks202611', 'public_key' => $pub, 'status' => 'pending'],
        ]);
        $this->assertArrayHasKey('dkim:ks202601._domainkey.example.com', $r);
        $this->assertArrayHasKey('dkim_next:ks202611._domainkey.example.com', $r);
        $this->assertSame(DkimKeys::txtValue($pub), $r['dkim:ks202601._domainkey.example.com']['value']);
        $this->assertNotSame([], $r['dkim:ks202601._domainkey.example.com']['chunks'], 'a long key comes with its 255-character pieces');
    }

    public function test_without_the_server_address_the_server_records_are_left_out_rather_than_guessed(): void
    {
        foreach (Records::for(self::DOMAIN, [], '', '') as $r) {
            $this->assertStringNotContainsString('ip4:', $r['value']);
            $this->assertNotSame('A', $r['type']);
        }
    }
}
