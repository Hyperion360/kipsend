<?php // tests/Dns/RecordsEdgeCasesTest.php
namespace App\Tests\Dns;

use App\Dns\Records;
use PHPUnit\Framework\TestCase;

/** Which rows appear for each key state and server setup, IPv6 spelling, and long values split for DNS. */
final class RecordsEdgeCasesTest extends TestCase
{
    private const DOMAIN = ['name' => 'Example.TEST', 'bounce_domain' => 'Bounces.Example.TEST'];

    private static function key(string $selector, string $status, string $pub = 'PUBKEY'): array
    {
        return ['selector' => $selector, 'public_key' => $pub, 'status' => $status];
    }

    /** @return array<string, array<string,mixed>> rows keyed by their title */
    private function rows(array $keys = [], string $ip = '192.0.2.10', string $helo = 'mail.sender.test'): array
    {
        $out = [];
        foreach (Records::for(self::DOMAIN, $keys, $ip, $helo) as $r) $out[$r['title']] = $r;
        return $out;
    }

    public function test_without_a_server_address_or_name_only_the_dmarc_and_any_dkim_rows_appear(): void
    {
        foreach ([['', 'mail.sender.test'], ['192.0.2.10', ''], ['', '']] as [$ip, $helo]) {
            $rows = $this->rows([self::key('ks1', 'active')], $ip, $helo);
            $this->assertSame(['DKIM (Current Key)', 'DMARC'], array_keys($rows), "ip='$ip' helo='$helo'");
        }
    }

    public function test_with_no_keys_there_is_no_dkim_row_and_the_order_is_server_then_mail_then_bounce(): void
    {
        $this->assertSame(
            ['Server Address (A)', 'Reverse DNS (PTR)', 'SPF', 'DMARC', 'Bounce MX', 'Bounce SPF'],
            array_keys($this->rows())
        );
    }

    public function test_names_are_lowercased_and_the_dmarc_suggestion_uses_the_bounce_domain(): void
    {
        $rows = $this->rows([self::key('ks1', 'active')]);
        $this->assertSame('ks1._domainkey.example.test', $rows['DKIM (Current Key)']['host']);
        $this->assertSame('example.test', $rows['SPF']['host']);
        $this->assertSame('_dmarc.example.test', $rows['DMARC']['host']);
        $this->assertSame('v=DMARC1; p=none; rua=mailto:dmarc@bounces.example.test', $rows['DMARC']['value']);
        $this->assertSame('bounces.example.test', $rows['Bounce MX']['host']);
        $this->assertSame('10 mail.sender.test.', $rows['Bounce MX']['value']);
        $this->assertSame('bounces.example.test', $rows['Bounce SPF']['host']);
    }

    public function test_a_first_key_is_labelled_as_such_and_a_second_pending_key_is_the_next_key(): void
    {
        $first = $this->rows([self::key('ks1', 'pending')]);
        $this->assertSame('dkim', $first['DKIM (First Key)']['check']);

        $next = $this->rows([self::key('ks1', 'active'), self::key('ks2', 'pending', 'NEWPUB')]);
        $this->assertSame('dkim', $next['DKIM (Current Key)']['check']);
        $this->assertSame('dkim_next', $next['DKIM (New Key, Not Signing Yet)']['check']);
        $this->assertSame('v=DKIM1; k=rsa; p=NEWPUB', $next['DKIM (New Key, Not Signing Yet)']['value']);
        $this->assertSame('ks2._domainkey.example.test', $next['DKIM (New Key, Not Signing Yet)']['host']);
        $this->assertStringContainsString('Do not remove the current one', $next['DKIM (New Key, Not Signing Yet)']['note']);
    }

    public function test_a_retired_key_is_listed_only_while_another_key_is_active_and_carries_no_check(): void
    {
        $rotated = $this->rows([self::key('ks0', 'retired'), self::key('ks1', 'active')]);
        $this->assertSame('', $rotated['DKIM (Old Key)']['check']);
        $this->assertStringContainsString('Leave it published', $rotated['DKIM (Old Key)']['note']);
        $this->assertArrayNotHasKey('DKIM (Old Key)', $this->rows([self::key('ks0', 'retired')]));
        $this->assertArrayNotHasKey('DKIM (Old Key)', $this->rows([self::key('ks0', 'retired'), self::key('ks1', 'pending')]));
    }

    public function test_an_unknown_key_status_is_ignored_and_the_last_key_of_a_status_wins(): void
    {
        $rows = $this->rows([self::key('ks0', 'weird'), self::key('ks1', 'active', 'ONE'), self::key('ks2', 'active', 'TWO')]);
        $this->assertSame(['DKIM (Current Key)'], array_values(array_filter(array_keys($rows), fn($t) => str_starts_with($t, 'DKIM'))));
        $this->assertSame('v=DKIM1; k=rsa; p=TWO', $rows['DKIM (Current Key)']['value']);
    }

    public function test_an_ipv4_server_gets_a_and_ip4_and_an_ipv6_server_gets_aaaa_and_ip6(): void
    {
        $v4 = $this->rows();
        $this->assertSame(['A', 'v=spf1 ip4:192.0.2.10 -all', 'v=spf1 ip4:192.0.2.10 -all'], [$v4['Server Address (A)']['type'], $v4['SPF']['value'], $v4['Bounce SPF']['value']]);
        $this->assertSame('10.2.0.192.in-addr.arpa', $v4['Reverse DNS (PTR)']['host']);
        $this->assertSame('mail.sender.test.', $v4['Reverse DNS (PTR)']['value']);

        $v6 = $this->rows([], '2001:db8::10');
        $this->assertSame(['AAAA', 'v=spf1 ip6:2001:db8::10 -all', 'v=spf1 ip6:2001:db8::10 -all'], [$v6['Server Address (A)']['type'], $v6['SPF']['value'], $v6['Bounce SPF']['value']]);
        $this->assertStringContainsString('add ip6:2001:db8::10 to it', $v6['SPF']['note']);
        $this->assertSame('0.1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2.ip6.arpa', $v6['Reverse DNS (PTR)']['host']);
    }

    public function test_reverse_name_expands_abbreviated_ipv6_and_returns_garbage_unchanged(): void
    {
        $this->assertSame('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.ip6.arpa', Records::reverseName('::1'));
        $this->assertSame(Records::reverseName('2001:db8::1'), Records::reverseName('2001:0DB8:0:0:0:0:0:1'));
        $this->assertSame('1.0.0.127.in-addr.arpa', Records::reverseName('127.0.0.1'));
        foreach (['not-an-ip', '', '1.2.3', '256.1.1.1'] as $bad) $this->assertSame($bad, Records::reverseName($bad));
    }

    public function test_only_values_over_255_characters_are_chunked_and_the_chunks_rejoin_exactly(): void
    {
        $long = str_repeat('A', 600);
        $rows = $this->rows([self::key('ks1', 'active', $long)]);
        $dkim = $rows['DKIM (Current Key)'];
        $this->assertSame($dkim['value'], implode('', $dkim['chunks']));
        $this->assertSame([255, 255], array_map('strlen', array_slice($dkim['chunks'], 0, 2)));
        $this->assertLessThanOrEqual(255, strlen(end($dkim['chunks'])));
        $this->assertSame([], $rows['SPF']['chunks']);
    }

    public function test_the_chunk_boundary_is_exactly_255(): void
    {
        $prefix = strlen('v=DKIM1; k=rsa; p=');
        $at = $this->rows([self::key('ks1', 'active', str_repeat('A', 255 - $prefix))])['DKIM (Current Key)'];
        $this->assertSame(255, strlen($at['value']));
        $this->assertSame([], $at['chunks']);
        $over = $this->rows([self::key('ks1', 'active', str_repeat('A', 256 - $prefix))])['DKIM (Current Key)'];
        $this->assertSame([255, 1], array_map('strlen', $over['chunks']));
    }

    public function test_every_row_has_the_same_fields(): void
    {
        foreach (Records::for(self::DOMAIN, [self::key('ks1', 'active')], '192.0.2.10', 'mail.sender.test') as $r) {
            $this->assertSame(['check', 'chunks', 'host', 'note', 'title', 'type', 'value'], (function (array $r) { ksort($r); return array_keys($r); })($r));
        }
    }
}
