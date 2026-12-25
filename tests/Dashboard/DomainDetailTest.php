<?php // tests/Dashboard/DomainDetailTest.php
namespace App\Tests\Dashboard;
use App\Dns\DkimKeys;

final class DomainDetailTest extends DashboardTestCase
{
    public function test_the_page_spells_out_every_record_to_publish(): void
    {
        $body = $this->ok($this->admin->get('/domains/show/1'));
        foreach (['mail.sender.test', '192.0.2.10', 'v=spf1', '_dmarc.example.com', 'v=DMARC1', 'bounces.example.com', 'parent domain already enforces', 'Not checked'] as $s) {
            $this->assertStringContainsString($s, $body, $s);
        }
        $this->assertStringContainsString('10.2.0.192.in-addr.arpa', $body, 'the reverse name the hosting provider must set');
        $this->assertStringContainsString('<form method="post" action="/domains/check/1"', $body);
    }

    public function test_an_unknown_domain_is_a_plain_404(): void
    {
        $this->assertSame(404, $this->admin->get('/domains/show/99')->status);
    }

    public function test_check_now_stores_a_verdict_per_check_and_the_page_shows_it(): void
    {
        $this->zone->zone = ['example.com' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']]];
        $this->admin->postWithToken('/domains/check/1');
        $this->assertGreaterThan(0, (int) $this->db->one('SELECT COUNT(*) n FROM dns_checks WHERE domain_id = 1')['n']);
        $body = $this->ok($this->admin->get('/domains/show/1'));
        $this->assertStringContainsString('Checked', $body, 'the flash');
        $this->assertMatchesRegularExpression('/ks-badge--(ok|bad|warn)/', $body);
        $this->assertStringContainsString('example.com has no SPF record.', $body, 'the message, not just a colour');
        $this->assertStringContainsString('Failing', $body);
        $this->assertStringContainsString('UTC', $body, 'last-checked time');
    }

    public function test_check_now_says_plainly_when_the_server_is_not_configured(): void
    {
        $this->useServices(['server_ip' => '', 'helo_name' => '']);
        $this->admin->postWithToken('/domains/check/1');
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM dns_checks')['n']);
        $this->assertStringContainsString('KIPSEND_SERVER_IP', $this->ok($this->admin->get('/domains/show/1')));
    }

    public function test_the_list_links_to_the_detail_page_with_a_one_word_status(): void
    {
        $this->db->query("INSERT INTO dns_checks (domain_id, \"check\", status, message, checked_at) VALUES (1, 'spf', 'fail', 'missing', '2026-11-01 00:00:00')");
        $body = $this->ok($this->admin->get('/domains'));
        $this->assertStringContainsString('Failing', $body);
        $this->assertStringContainsString('href="/domains/show/1"', $body);
    }

    public function test_a_key_is_not_activated_until_its_record_is_live(): void
    {
        $this->admin->postWithToken('/domains/generatekey/1');
        $key = $this->db->one("SELECT * FROM dkim_keys WHERE domain_id = 1");
        $this->assertSame('pending', $key['status']);

        // Nothing published yet: refused, with the reason, and the key stays pending.
        $this->admin->postWithToken('/domains/activatekey/1');
        $this->assertStringContainsString('not live in DNS yet', $this->ok($this->admin->get('/domains/show/1')));
        $this->assertSame('pending', $this->db->one('SELECT status FROM dkim_keys WHERE id = ?', [$key['id']])['status']);
        $this->assertFileDoesNotExist($this->tmp . '/dkim/KeyTable');

        $this->zone->zone = ["{$key['selector']}._domainkey.example.com" => ['TXT' => [DkimKeys::txtValue($key['public_key'])]]];
        $this->admin->postWithToken('/domains/activatekey/1');
        $this->assertSame('active', $this->db->one('SELECT status FROM dkim_keys WHERE id = ?', [$key['id']])['status']);
        $this->assertStringContainsString($key['selector'] . '._domainkey.example.com', (string) file_get_contents($this->tmp . '/dkim/KeyTable'));
        $this->assertStringContainsString('few days', $this->ok($this->admin->get('/domains/show/1')));
    }

    public function test_a_second_pending_key_is_refused(): void
    {
        $this->admin->postWithToken('/domains/generatekey/1');
        $this->admin->postWithToken('/domains/generatekey/1');
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM dkim_keys')['n']);
        $this->assertStringContainsString('already waiting', $this->ok($this->admin->get('/domains/show/1')));
    }

    public function test_rotating_an_active_key_keeps_the_old_one_signing_until_the_new_record_passes(): void
    {
        $this->admin->postWithToken('/domains/generatekey/1');
        $first = $this->db->one('SELECT * FROM dkim_keys');
        $this->zone->zone = ["{$first['selector']}._domainkey.example.com" => ['TXT' => [DkimKeys::txtValue($first['public_key'])]]];
        $this->admin->postWithToken('/domains/activatekey/1');

        $this->admin->postWithToken('/domains/generatekey/1');
        $second = $this->db->one("SELECT * FROM dkim_keys WHERE status = 'pending'");
        $this->assertNotSame($first['selector'], $second['selector'], 'a fresh selector, so both records can coexist');
        $this->admin->postWithToken('/domains/activatekey/1');
        $this->assertSame('active', $this->db->one('SELECT status FROM dkim_keys WHERE id = ?', [$first['id']])['status'], 'refused: the new record is not published');

        $this->zone->zone["{$second['selector']}._domainkey.example.com"] = ['TXT' => [DkimKeys::txtValue($second['public_key'])]];
        $this->admin->postWithToken('/domains/activatekey/1');
        $this->assertSame('active', $this->db->one('SELECT status FROM dkim_keys WHERE id = ?', [$second['id']])['status']);
        $this->assertStringContainsString($second['selector'], (string) file_get_contents($this->tmp . '/dkim/KeyTable'));
    }
}
