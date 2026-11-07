<?php // tests/Dashboard/DomainsTest.php
namespace App\Tests\Dashboard;

final class DomainsTest extends DashboardTestCase
{
    public function test_the_list_shows_status_volume_and_the_dns_placeholder(): void
    {
        $this->seedStats(gmdate('Y-m-d'), 12, 10, 1);
        $body = $this->ok($this->admin->get('/domains'));
        foreach (['example.com', 'Active', 'Pending', 'newsletter.test', 'bounces.example.com'] as $s) $this->assertStringContainsString($s, $body);
        $this->assertStringContainsString('<td class="ks-num">12</td>', $body);
        $this->assertStringContainsString('DNS checks appear here after the next update', $body);
        $this->assertStringContainsString('data-slot="dns-checks"', $body);
    }

    public function test_add_creates_a_pending_domain_and_refuses_duplicates_and_junk(): void
    {
        $this->admin->postWithToken('/domains/add', ['name' => ' Shop.Example.org ']);
        $row = $this->db->one("SELECT status, bounce_domain FROM domains WHERE name = 'shop.example.org'");
        $this->assertSame(['pending', 'bounces.shop.example.org'], array_values($row));
        $this->assertStringContainsString('added as pending', $this->ok($this->admin->get('/domains')));

        $this->admin->postWithToken('/domains/add', ['name' => 'shop.example.org']);
        $this->assertStringContainsString('already on the list', $this->ok($this->admin->get('/domains')));
        foreach (['no spaces.com', 'nodots', '-bad.com', 'a.com/path'] as $bad) $this->admin->postWithToken('/domains/add', ['name' => $bad]);
        $this->assertSame(3, (int) $this->db->one('SELECT COUNT(*) AS n FROM domains')['n']);
    }

    public function test_activate_and_deactivate(): void
    {
        $this->admin->postWithToken('/domains/activate/2');
        $this->assertSame('active', $this->db->one('SELECT status FROM domains WHERE id = 2')['status']);
        $this->admin->postWithToken('/domains/deactivate/1');
        $this->assertSame('disabled', $this->db->one('SELECT status FROM domains WHERE id = 1')['status']);
        $this->assertStringContainsString('Disabled', $this->ok($this->admin->get('/domains')));
        $this->admin->postWithToken('/domains/activate/99');
        $this->assertStringContainsString('no longer exists', $this->ok($this->admin->get('/domains')));
    }
}
