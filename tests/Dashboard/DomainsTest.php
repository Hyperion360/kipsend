<?php // tests/Dashboard/DomainsTest.php
namespace App\Tests\Dashboard;

final class DomainsTest extends DashboardTestCase
{
    public function test_the_list_shows_status_volume_and_a_dns_status_link(): void
    {
        $this->seedStats(gmdate('Y-m-d'), 12, 10, 1);
        $body = $this->ok($this->admin->get('/domains'));
        foreach (['example.com', 'Active', 'Pending', 'newsletter.test', 'bounces.example.com'] as $s) $this->assertStringContainsString($s, $body);
        $this->assertStringContainsString('<td class="ks-num">12</td>', $body);
        $this->assertStringContainsString('href="/domains/show/1"', $body);
        $this->assertStringContainsString('Not checked', $body);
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

    public function test_activating_by_hand_switches_the_waiting_dkim_key_on(): void
    {
        (new \App\Dns\DkimKeys($this->db, $this->tmp . '/dkim'))->generate(2, 'example.test', 'ks202611');

        $this->admin->postWithToken('/domains/activate/2');

        $this->assertSame('active', $this->db->one('SELECT status FROM dkim_keys WHERE domain_id = 2')['status']);
        $this->assertStringContainsString('ks202611._domainkey.', (string) file_get_contents($this->tmp . '/dkim/SigningTable'));
    }

    public function test_a_domain_with_no_key_to_sign_with_cannot_be_switched_on_by_hand(): void
    {
        // A retired key signs nothing, so it does not count.
        $this->db->query("INSERT INTO dkim_keys (domain_id, selector, private_key_path, public_key, status, created_at) VALUES (2, 'old', '/nowhere', 'p', 'retired', '2026-01-01 00:00:00')");

        $this->admin->postWithToken('/domains/activate/2');

        $this->assertSame('pending', $this->db->one('SELECT status FROM domains WHERE id = 2')['status']);
        $this->assertStringContainsString('newsletter.test has no DKIM key', $this->ok($this->admin->get('/domains')));
    }

    public function test_a_relay_signs_with_its_own_keys_so_none_is_needed_to_switch_a_domain_on(): void
    {
        $this->useServices(['provider' => 'ses']);

        $this->admin->postWithToken('/domains/activate/2');

        $this->assertSame('active', $this->db->one('SELECT status FROM domains WHERE id = 2')['status']);
    }

    public function test_a_domain_is_turned_on_and_off_in_the_same_words_as_a_webhook(): void
    {
        $page = $this->ok($this->admin->get('/domains'));
        $this->assertStringContainsString('aria-label="Turn off example.com">Turn Off</button>', $page);
        $this->assertStringContainsString('aria-label="Turn on newsletter.test">Turn On</button>', $page);
    }

    public function test_activate_and_deactivate(): void
    {
        (new \App\Dns\DkimKeys($this->db, $this->tmp . '/dkim'))->generate(2, 'newsletter.test', 'ks202611');
        $this->admin->postWithToken('/domains/activate/2');
        $this->assertSame('active', $this->db->one('SELECT status FROM domains WHERE id = 2')['status']);
        $this->admin->postWithToken('/domains/deactivate/1');
        $this->assertSame('disabled', $this->db->one('SELECT status FROM domains WHERE id = 1')['status']);
        $page = $this->ok($this->admin->get('/domains'));
        $this->assertStringContainsString('The domain is off and sends nothing.', $page);
        $this->assertStringContainsString('>Off</span>', $page);
        $this->admin->postWithToken('/domains/activate/99');
        $this->assertStringContainsString('no longer exists', $this->ok($this->admin->get('/domains')));
    }

    public function test_port_587_hears_at_once_about_a_domain_turned_on_or_off(): void
    {
        $listed = fn () => (string) @file_get_contents($this->tmp . '/postfix/kipsend-sender-domains');
        (new \App\Dns\DkimKeys($this->db, $this->tmp . '/dkim'))->generate(2, 'newsletter.test', 'ks202611');

        $this->admin->postWithToken('/domains/activate/2');
        $this->assertSame("newsletter.test\n", $listed());

        $this->admin->postWithToken('/domains/deactivate/2');
        $this->assertSame('', $listed());
    }

    public function test_postfix_hears_at_once_about_a_new_domains_bounce_address(): void
    {
        $listed = fn () => (string) @file_get_contents($this->tmp . '/postfix/kipsend-bounce-domains');

        $this->admin->postWithToken('/domains/add', ['name' => 'no spaces.com']);
        $this->assertSame('', $listed(), 'a refused domain must not rewrite the list');

        $this->admin->postWithToken('/domains/add', ['name' => 'shop.example.org']);
        $this->assertStringContainsString("bounces.shop.example.org\n", $listed());
    }

    public function test_a_bounce_domain_that_overlaps_another_domain_is_refused(): void
    {
        $count = fn () => (int) $this->db->one('SELECT COUNT(*) AS n FROM domains')['n'];
        $before = $count();
        // Equal to, or under, an existing sending domain or bounce domain; equal to the domain itself.
        foreach (['example.com', 'mail.example.com', 'bounces.example.com', 'x.bounces.example.com', 'newsletter.test', 'shop.example.org'] as $bounce) {
            $this->admin->postWithToken('/domains/add', ['name' => 'shop.example.org', 'bounce_domain' => $bounce]);
        }
        $this->assertSame($before, $count());
        $this->assertStringContainsString('bounce domain', $this->ok($this->admin->get('/domains')));
        // A sibling that merely shares a suffix string is fine.
        $this->admin->postWithToken('/domains/add', ['name' => 'shop.example.org', 'bounce_domain' => 'bounces.shop.example.org']);
        $this->assertSame($before + 1, $count());
        $this->admin->postWithToken('/domains/add', ['name' => 'other.org', 'bounce_domain' => 'notexample.com']);
        $this->assertSame($before + 2, $count());
    }

    public function test_the_shared_validator_serves_the_command_line_too(): void
    {
        $list = new \App\Dashboard\DomainList($this->db);
        $this->assertNull($list->register('a.example.org', null));
        $this->assertSame('bounces.a.example.org', $this->db->one("SELECT bounce_domain FROM domains WHERE name = 'a.example.org'")['bounce_domain']);
        $this->assertStringContainsString('domain name', (string) $list->register('Bad Name', null));
        $this->assertStringContainsString('domain name', (string) $list->register('b.example.org', 'no spaces'));
        $this->assertStringContainsString('bounce domain', (string) $list->register('b.example.org', 'bounces.example.com'));
        $this->assertStringContainsString('already on the list', (string) $list->register('example.com', null));
    }

    public function test_a_trailing_dot_typed_the_dns_way_is_dropped(): void
    {
        $list = new \App\Dashboard\DomainList($this->db);
        $this->assertNull($list->register('Dotted.example.org. ', 'bounce.example.org.'));
        $this->assertSame(
            ['name' => 'dotted.example.org', 'bounce_domain' => 'bounce.example.org'],
            $this->db->one("SELECT name, bounce_domain FROM domains WHERE name LIKE 'dotted%'"),
        );
        $this->assertStringContainsString('already on the list', (string) $list->register('dotted.example.org', 'bounce2.example.org'));
        // One dot is the DNS root. Two is a typing mistake.
        $this->assertStringContainsString('domain name', (string) $list->register('two.example.org..', null));
        // Dropping the dot can leave a line break, which would slip a taken name past the overlap check.
        $this->assertStringContainsString('domain name', (string) $list->register('shop.example.org', "example.com\n."));
        $this->assertStringContainsString('domain name', (string) $list->register("shop.example.org\n.", null));
        $this->assertFalse(\App\Dashboard\DomainList::validName("example.com\n"));
    }
}
