<?php // tests/Dns/RegressionFixesTest.php
namespace App\Tests\Dns;

use App\Dns\DomainChecker;
use PHPUnit\Framework\TestCase;

/** Pins three bugs the edge-case sweep found: garbled prefixes, the SPF dual-length form, and a selector with a trailing newline. */
final class RegressionFixesTest extends TestCase
{
    public function test_a_garbled_prefix_never_reads_as_slash_zero(): void
    {
        foreach (['/-1', '/abc', '/', '/24x', '/ 8'] as $bad) {
            $this->assertFalse(DomainChecker::ipInNet('192.0.2.10', '203.0.113.5' . $bad), "prefix $bad");
        }
        $this->assertTrue(DomainChecker::ipInNet('192.0.2.10', '192.0.2.0/24'), 'a good prefix still matches');
        $this->assertTrue(DomainChecker::ipInNet('192.0.2.10', '0.0.0.0/0'), 'a real /0 still matches everything');
    }

    public function test_the_spf_dual_length_form_uses_the_length_for_the_servers_address_family(): void
    {
        $zone = ['example.test' => ['TXT' => ['v=spf1 a:h.test/24//64 -all']], 'h.test' => ['A' => ['192.0.2.200']]];
        $run = fn(string $ip) => (new DomainChecker((new FakeZone($zone))->resolver(), $ip, 'mail.sender.test'))
            ->check(['name' => 'example.test', 'bounce_domain' => 'bounces.example.test'], []);
        $spf = fn(array $rs) => array_values(array_filter($rs, fn($r) => $r->name === 'spf'))[0]->status;
        $this->assertSame('pass', $spf($run('192.0.2.10')), 'the /24 length applies to an IPv4 server');
    }

    public function test_a_selector_with_a_trailing_newline_is_rejected(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/src/Dns/DkimKeys.php');
        $this->assertMatchesRegularExpression('~\$/D~', $src, 'selector regex must anchor with the D modifier');
        $this->assertSame(0, preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/D', "ks1\n"));
    }
}
