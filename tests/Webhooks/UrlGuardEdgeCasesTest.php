<?php // tests/Webhooks/UrlGuardEdgeCasesTest.php
namespace App\Tests\Webhooks;
use App\Webhooks\UrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Address-range boundaries, disguised hosts and mixed DNS answers: the places a request-forgery guard leaks. */
final class UrlGuardEdgeCasesTest extends TestCase
{
    private function guard(array $answers = [], bool $internal = false): UrlGuard
    {
        return new UrlGuard(null, fn (string $h) => $answers[$h] ?? [], $internal);
    }

    /** @return array<string, array{string, bool}> */
    public static function addresses(): array
    {
        return [
            'just below 10/8' => ['9.255.255.255', true], '10 start' => ['10.0.0.0', false], '10 end' => ['10.255.255.255', false], 'just above 10/8' => ['11.0.0.0', true],
            'below 172.16' => ['172.15.255.255', true], '172.16 start' => ['172.16.0.0', false], '172.31 end' => ['172.31.255.255', false], 'above 172.31' => ['172.32.0.0', true],
            'below cgnat' => ['100.63.255.255', true], 'cgnat start' => ['100.64.0.0', false], 'cgnat end' => ['100.127.255.255', false], 'above cgnat' => ['100.128.0.0', true],
            '192.168 edge' => ['192.168.255.255', false], 'below 192.168' => ['192.167.255.255', true],
            'link local metadata' => ['169.254.169.254', false], 'loopback high' => ['127.255.255.255', false], 'this network' => ['0.1.2.3', false],
            'benchmark start' => ['198.18.0.0', false], 'benchmark end' => ['198.19.255.255', false], 'above benchmark' => ['198.20.0.0', true],
            'multicast' => ['224.0.0.1', false], 'reserved top' => ['255.255.255.255', false], 'below multicast' => ['223.255.255.255', true],
            'doc net 1' => ['192.0.2.1', false], 'doc net 2' => ['198.51.100.9', false], 'doc net 3' => ['203.0.113.9', false],
            'plain public' => ['93.184.216.34', true], 'dns public' => ['8.8.8.8', true],
            'v6 loopback' => ['::1', false], 'v6 unspecified' => ['::', false], 'v6 unique local' => ['fd12:3456::1', false], 'v6 link local' => ['fe80::1', false],
            'v6 site local' => ['fec0::1', false], 'v6 multicast' => ['ff02::1', false], 'v6 docs' => ['2001:db8::1', false], 'v6 6to4' => ['2002:7f00:1::', false],
            'v6 public' => ['2606:4700:4700::1111', true], 'v6 just below fc00' => ['fbff::1', true],
            'mapped loopback' => ['::ffff:127.0.0.1', false], 'mapped private' => ['::ffff:10.1.2.3', false], 'mapped public' => ['::ffff:8.8.8.8', true],
            'nat64 well-known' => ['64:ff9b::7f00:1', false],
            'junk' => ['not-an-ip', false], 'empty' => ['', false], 'four octets too big' => ['256.1.1.1', false],
            // IPv6 prefixes that end inside a byte: the last address in and the first one out.
            '2001::/23 end' => ['2001:1ff:ffff:ffff:ffff:ffff:ffff:ffff', false], 'above 2001::/23' => ['2001:200::', true],
            'below fc00::/7' => ['fbff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', true], 'fc00::/7 end' => ['fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', false], 'above fc00::/7' => ['fe00::', true],
            'below fe80::/10' => ['fe7f:ffff::', true], 'fe80::/10 end' => ['febf:ffff::', false], 'fec0::/10 end' => ['feff:ffff::', false],
            '100::/64 end' => ['100::ffff:ffff:ffff:ffff', false], 'above 100::/64' => ['100:0:0:1::', true], 'above 64:ff9b:1::/48' => ['64:ff9b:2::', true],
            // An IPv6 address whose first bytes spell a blocked IPv4 range is not that range.
            'v6 spelling 10/8' => ['a00::1', true], 'v6 spelling 127/8' => ['7f00::1', true], 'v6 spelling 192.168/16' => ['c0a8::1', true],
            // ... and the reverse: an IPv4 address whose bytes spell 2001:db8 is judged as IPv4.
            'v4 spelling 2001:db8' => ['32.1.13.184', true],
        ];
    }

    #[DataProvider('addresses')]
    public function test_each_range_boundary_is_judged_correctly(string $ip, bool $public): void
    {
        $this->assertSame($public, UrlGuard::isPublic($ip), $ip);
    }

    /** @return array<string, array{string}> */
    public static function refusedUrls(): array
    {
        return [
            'loopback literal' => ['https://127.0.0.1/hook'], 'v6 loopback literal' => ['https://[::1]/hook'], 'metadata' => ['https://169.254.169.254/latest'],
            'decimal ip' => ['https://2130706433/'], 'hex ip' => ['https://0x7f.1/'], 'octal ip' => ['https://0177.0.0.1/'], 'short ip' => ['https://127.1/'],
            'userinfo' => ['https://user:pw@example.com/'], 'user only' => ['https://user@example.com/'], 'ftp' => ['ftp://example.com/'], 'file' => ['file:///etc/passwd'],
            'gopher' => ['gopher://example.com/'], 'no scheme' => ['example.com/hook'], 'scheme only' => ['https://'], 'empty' => [''], 'javascript' => ['javascript:alert(1)'],
            'underscore host' => ['https://bad_host.example.com/'], 'space host' => ['https://exa mple.com/'], 'trailing dash only label' => ['https://-.-/'],
            'numeric last label' => ['https://example.123/'], 'port zero' => ['https://example.com:0/'], 'http plain' => ['http://example.com/'],
            'mapped loopback literal' => ['https://[::ffff:127.0.0.1]/'],
        ];
    }

    #[DataProvider('refusedUrls')]
    public function test_disguised_or_malformed_urls_are_refused_before_any_connection(string $url): void
    {
        $g = new UrlGuard(null, fn (string $h) => ['93.184.216.34']);
        $r = $g->check($url);
        $this->assertNotNull($r['error'], $url);
        $this->assertNull($r['ip'], $url);
    }

    public function test_localhost_is_refused_because_it_resolves_to_loopback(): void
    {
        $r = $this->guard(['localhost' => ['127.0.0.1', '::1']])->check('https://localhost/');
        $this->assertStringContainsString('private or reserved', (string) $r['error']);
    }

    public function test_the_length_limit_is_exactly_500(): void
    {
        $base = 'https://example.com/';
        $ok = $base . str_repeat('a', 500 - strlen($base));
        $this->assertNull($this->guard(['example.com' => ['93.184.216.34']])->check($ok)['error']);
        $this->assertStringContainsString('500', (string) $this->guard(['example.com' => ['93.184.216.34']])->check($ok . 'a')['error']);
    }

    public function test_one_private_record_among_public_ones_refuses_whatever_the_order(): void
    {
        foreach ([['93.184.216.34', '10.0.0.5'], ['10.0.0.5', '93.184.216.34'], ['93.184.216.34', '2606:4700::1', 'fe80::1']] as $ips) {
            $r = $this->guard(['example.com' => $ips])->check('https://example.com/');
            $this->assertStringContainsString('private or reserved', (string) $r['error'], implode(',', $ips));
            $this->assertNull($r['ip']);
        }
    }

    public function test_the_first_public_answer_is_the_one_to_connect_to_and_names_are_case_folded(): void
    {
        $r = $this->guard(['example.com' => ['93.184.216.34', '8.8.8.8']])->check('https://EXAMPLE.Com./hook');
        // A trailing dot is not a valid label, so it is refused rather than silently trimmed.
        $this->assertNotNull($r['error']);
        $r = $this->guard(['example.com' => ['93.184.216.34', '8.8.8.8']])->check('https://EXAMPLE.Com/hook?x=1#f');
        $this->assertSame(['error' => null, 'ip' => '93.184.216.34'], $r);
    }

    public function test_a_name_that_does_not_resolve_says_so(): void
    {
        $this->assertStringContainsString('could not be resolved', (string) $this->guard()->check('https://nope.example.com/')['error']);
    }

    public function test_a_public_literal_with_a_port_is_accepted_and_a_bracketed_v6_is_unwrapped(): void
    {
        $this->assertSame('93.184.216.34', $this->guard()->check('https://93.184.216.34:8443/x')['ip']);
        $this->assertSame('2606:4700:4700::1111', $this->guard()->check('https://[2606:4700:4700::1111]/x')['ip']);
    }

    public function test_the_operator_opt_in_allows_private_addresses_and_plain_http_but_not_junk(): void
    {
        $g = $this->guard(['push.lan' => ['10.0.0.9']], true);
        $this->assertSame('10.0.0.9', $g->check('http://push.lan/notify')['ip']);
        $this->assertSame('127.0.0.1', $g->check('http://127.0.0.1:9000/')['ip']);
        $this->assertNotNull($g->check('ftp://push.lan/')['error']);
        $this->assertNotNull($g->check('http://user:pw@push.lan/')['error']);
        $this->assertNotNull($g->check('http://bad_host/')['error']);
    }

    public function test_http_is_refused_by_default_and_the_webhook_flag_is_not_a_back_door_for_ip_ranges(): void
    {
        $app = new \Kip\App(['kipsend' => ['webhooks_allow_http' => true]]);
        $g = new UrlGuard($app, fn () => ['10.0.0.9']);
        $this->assertNull((new UrlGuard($app, fn () => ['93.184.216.34']))->check('http://example.com/')['error']);
        $this->assertStringContainsString('private', (string) $g->check('http://example.com/')['error']);
    }
}
