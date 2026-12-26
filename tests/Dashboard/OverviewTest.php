<?php // tests/Dashboard/OverviewTest.php
namespace App\Tests\Dashboard;

final class OverviewTest extends DashboardTestCase
{
    public function test_it_shows_today_and_thirty_day_totals_rates_and_the_graph(): void
    {
        $today = gmdate('Y-m-d');
        $this->seedStats($today, 100, 90, 5, 3, 1);
        $this->seedStats(gmdate('Y-m-d', time() - 5 * 86400), 300, 280, 15, 2, 1);
        $this->seedStats(gmdate('Y-m-d', time() - 45 * 86400), 9999, 9999, 0); // outside the window
        $body = $this->ok($this->admin->get('/dashboard'));

        $this->assertStringContainsString('<dd>400</dd>', $body, '30 day sent');
        $this->assertStringContainsString('<dd>100</dd>', $body, 'today sent');
        $this->assertStringNotContainsString('9,999', $body);
        $this->assertStringContainsString('5%', $body, 'bounce rate: 20 of 400');
        $this->assertStringContainsString('0.54%', $body, 'complaint rate: 2 of 370');
        $this->assertStringContainsString('role="img"', $body);
        $this->assertStringContainsString('<caption class="ks-sr">', $body, 'the graph has a table alternative');
        $this->assertSame(30, substr_count($body, '<th scope="row">20'), 'one table row per day');
    }

    public function test_it_lists_what_needs_attention(): void
    {
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, daily_limit, created_at) VALUES ('mailer','ks_abcdef','h',10,'2026-01-01 00:00:00')");
        $keyId = (int) $this->db->lastInsertId();
        for ($i = 0; $i < 9; $i++) $this->seedMessage("m$i", "u$i@dest.test", 'queued', gmdate('Y-m-d H:i:s'), 1, $keyId);
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, daily_limit, created_at) VALUES ('quiet','ks_quiet00','h2',1000,'2026-01-01 00:00:00')");
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at, expires_at) VALUES ('a@x.test','hard_bounce','log','2026-01-01 00:00:00',NULL)");
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at, expires_at) VALUES ('b@x.test','soft_bounce','log','2026-01-01 00:00:00','2020-01-01 00:00:00')");
        $body = $this->ok($this->admin->get('/dashboard'));

        $this->assertStringContainsString('newsletter.test', $body);
        $this->assertStringContainsString('Pending', $body);
        $this->assertStringContainsString('mailer (ks_abcdef)', $body);
        $this->assertStringContainsString('9 of 10', $body);
        $this->assertStringNotContainsString('quiet (ks_quiet00)', $body);
        $this->assertMatchesRegularExpression('~Suppressed addresses.*?<a href="/suppressions">1</a>~s', $body, 'only the live suppression counts');
    }

    public function test_a_switched_off_or_paused_domain_or_key_needs_attention(): void
    {
        $this->db->query("UPDATE domains SET status = 'active'");
        foreach (['off' => "status = 'disabled'", 'held' => "paused_at = '2026-01-01 00:00:00'"] as $word => $change) {
            $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('$word.test', 'b.$word.test', 'active', '2026-01-01 00:00:00')");
            $this->db->query("UPDATE domains SET $change WHERE name = '$word.test'");
        }
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, daily_limit, created_at, paused_at) VALUES ('mailer','ks_abcdef','h',0,'2026-01-01 00:00:00','2026-01-01 00:00:00')");
        $body = $this->ok($this->admin->get('/dashboard'));
        $this->assertStringNotContainsString('Nothing needs attention', $body);
        $this->assertStringContainsString('<strong>off.test</strong> is switched off', $body);
        $this->assertStringContainsString('<strong>Domain held.test</strong> is paused', $body);
        $this->assertStringContainsString('<strong>API key mailer (ks_abcdef)</strong> is paused', $body);
    }

    public function test_a_calm_install_says_so(): void
    {
        $this->db->query("UPDATE domains SET status = 'active'");
        $this->assertStringContainsString('Nothing needs attention', $this->ok($this->admin->get('/dashboard')));
    }
}
