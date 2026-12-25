<?php // tests/Dns/DmarcParentTest.php
namespace App\Tests\Dns;

use App\Dns\DomainChecker;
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
        $this->assertSame('v=DMARC1; p=none; rua=mailto:postmaster@mail.example.test', $r->expected);
    }
}
