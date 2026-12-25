<?php // tests/Dns/DmarcParentTest.php
namespace App\Tests\Dns;

use App\Dns\DomainChecker;
use App\Provider\ProviderConfig;
use PHPUnit\Framework\TestCase;

final class DmarcParentTest extends TestCase
{
    private function dmarc(string $name, array $zone): object
    {
        $checker = new DomainChecker((new FakeZone($zone))->resolver(), '192.0.2.10', 'mail.sender.test');
        foreach ($checker->check(['name' => $name, 'bounce_domain' => "bounces.$name"], []) as $r) {
            if ($r->name === 'dmarc') return $r;
        }
        $this->fail('no dmarc result');
    }

    public function test_an_enforcing_parent_covers_the_subdomain(): void
    {
        $r = $this->dmarc('mail.example.test', ['_dmarc.example.test' => ['TXT' => ['v=DMARC1; p=reject']]]);
        $this->assertSame('pass', $r->status);
        $this->assertStringContainsString('_dmarc.example.test', $r->message);
    }

    public function test_the_parents_sp_tag_wins_over_p(): void
    {
        $r = $this->dmarc('mail.example.test', ['_dmarc.example.test' => ['TXT' => ['v=DMARC1; p=reject; sp=none']]]);
        $this->assertSame('warn', $r->status);
        $this->assertStringContainsString('_dmarc.example.test', $r->message);
        $this->assertStringStartsWith('v=DMARC1; p=none', (string) $r->expected);
    }

    public function test_the_subdomains_own_record_wins(): void
    {
        $r = $this->dmarc('mail.example.test', [
            '_dmarc.mail.example.test' => ['TXT' => ['v=DMARC1; p=quarantine']],
            '_dmarc.example.test' => ['TXT' => ['v=DMARC1; p=none']],
        ]);
        $this->assertSame('pass', $r->status);
        $this->assertStringContainsString('quarantine', $r->message);
    }

    public function test_a_failed_parent_lookup_is_unknown(): void
    {
        $r = $this->dmarc('mail.example.test', ['_dmarc.example.test' => ['TXT' => 'timeout']]);
        $this->assertSame('unknown', $r->status);
    }

    public function test_nothing_anywhere_still_suggests_a_record(): void
    {
        $r = $this->dmarc('mail.example.test', []);
        $this->assertSame('warn', $r->status);
        $this->assertSame('v=DMARC1; p=none; rua=mailto:dmarc@bounces.mail.example.test', $r->expected);
    }

    public function test_a_relay_still_suggests_the_postmaster_address(): void
    {
        $checker = new DomainChecker((new FakeZone([]))->resolver(), '192.0.2.10', 'mail.sender.test', new ProviderConfig('ses'));
        $found = array_values(array_filter($checker->check(['name' => 'example.test', 'bounce_domain' => 'bounces.example.test'], []), fn($r) => $r->name === 'dmarc'));
        $this->assertSame('v=DMARC1; p=none; rua=mailto:postmaster@example.test', $found[0]->expected);
    }

    public function test_an_own_record_without_p_ends_the_walk(): void
    {
        $parent = ['TXT' => ['v=DMARC1; p=reject']];
        $r = $this->dmarc('mail.example.test', ['_dmarc.mail.example.test' => ['TXT' => ['v=DMARC1']], '_dmarc.example.test' => $parent]);
        $this->assertSame('warn', $r->status);
        $this->assertStringContainsString('invalid', $r->message);
        $this->assertStringContainsString('_dmarc.mail.example.test', $r->message);

        $r = $this->dmarc('mail.example.test', ['_dmarc.mail.example.test' => ['TXT' => ['v=DMARC1; rua=mailto:a@example.test']], '_dmarc.example.test' => $parent]);
        $this->assertSame('warn', $r->status);
        $this->assertStringContainsString('only monitor', $r->message);
    }

    public function test_an_invalid_policy_value_never_passes(): void
    {
        foreach (['v=DMARC1; p=rejct', 'v=DMARC1; p=reject; sp=rejct'] as $txt) {
            foreach (['_dmarc.mail.example.test', '_dmarc.example.test'] as $host) {
                $r = $this->dmarc('mail.example.test', [$host => ['TXT' => [$txt]]]);
                $this->assertSame('warn', $r->status, "$txt at $host");
                $this->assertStringContainsString('invalid', $r->message);
                $r = $this->dmarc('mail.example.test', [$host => ['TXT' => ["$txt; rua=mailto:a@example.test"]]]);
                $this->assertSame('warn', $r->status, "$txt with rua at $host");
                $this->assertStringContainsString('only monitor', $r->message);
            }
        }
    }
}
