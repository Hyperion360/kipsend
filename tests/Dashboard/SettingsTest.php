<?php // tests/Dashboard/SettingsTest.php
namespace App\Tests\Dashboard;

final class SettingsTest extends DashboardTestCase
{
    public function test_the_page_reports_each_health_signal_in_plain_words(): void
    {
        $body = $this->ok($this->admin->get('/settings'));
        foreach (['Messages waiting in the queue', 'Log reader last ran', 'Never', 'Daily cap while the server warms up', 'Used today',
            'Google: ', 'Microsoft: ', 'Yahoo: ', 'Full speed', 'Sender Status', 'Nothing needs attention.', 'Blocklists', 'Reputation Signals',
            'Server DNS and Port 25', 'Run All Checks', 'Delivery history kept for', '30 days'] as $s) {
            $this->assertStringContainsString($s, $body, $s);
        }
        $this->assertStringContainsString('<dd>2</dd>', $body, 'queue depth from the injected reader');
    }

    public function test_the_page_says_how_long_unsubscribe_links_really_work(): void
    {
        foreach ([[[], 30], [['unsubscribe_days' => 90], 90], [['unsubscribe_days' => 7], 30]] as [$config, $days]) {
            $this->useServices($config);
            $this->assertStringContainsString("<dt>Unsubscribe links work for</dt><dd>$days days</dd>", $this->ok($this->admin->get('/settings')));
        }
    }

    public function test_an_unreadable_queue_shows_unknown_instead_of_failing(): void
    {
        $this->app->container->instance(\App\Ops\Services::class, new \App\Ops\Services($this->db, ['kipsend' => ['server_ip' => '', 'helo_name' => '', 'dkim_dir' => $this->tmp, 'postfix_dir' => $this->tmp, 'warmup_start' => 50]],
            ['shell' => function (): array { throw new \RuntimeException('no postqueue here'); }]));
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('Unknown', $body);
        $this->assertStringContainsString('could not be read', $body);
    }

    public function test_before_the_first_nightly_run_the_page_shows_the_configured_start(): void
    {
        $this->app->container->instance(\App\Ops\Services::class, new \App\Ops\Services($this->db, ['kipsend' => ['server_ip' => '', 'helo_name' => '', 'dkim_dir' => $this->tmp, 'postfix_dir' => $this->tmp, 'warmup_start' => 7]],
            ['shell' => function (): array { throw new \RuntimeException('no postqueue here'); }]));
        $this->assertStringContainsString('<dt>Daily cap while the server warms up</dt><dd>7</dd>', $this->ok($this->admin->get('/settings')));
    }

    public function test_warm_up_throttle_alerts_and_blocklists_show_their_state(): void
    {
        $this->db->query("INSERT INTO settings (\"key\", value, updated_at) VALUES ('warmup_cap', '100', '2026-11-07 00:00:00')");
        $this->db->query("INSERT INTO settings (\"key\", value, updated_at) VALUES ('throttle:google', '{\"level\":2,\"clean\":0}', '2026-11-07 00:00:00')");
        $this->seedMessage('pub-w', 'a@dest.test', 'delivered', gmdate('Y-m-d H:i:s'));
        $this->db->query("INSERT INTO alerts (\"key\", state, since, detail) VALUES ('blocklist:zen.spamhaus.org', 'fail', '2026-11-07 01:00:00', 'Listed on zen')");
        $this->db->query("INSERT INTO blocklist_checks (zone, listed, return_code, reason, error, checked_at, first_seen_listed) VALUES ('zen.spamhaus.org', 1, '127.0.0.2', 'test reason', NULL, '2026-11-07 01:00:00', '2026-11-07 01:00:00')");
        $this->db->query("INSERT INTO postmaster_stats (source, domain, day, spam_rate, domain_reputation, raw, fetched_at) VALUES ('google', 'example.com', '" . gmdate('Y-m-d') . "', 0.002, 'HIGH', '{}', '2026-11-07 01:00:00')");
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('<dd>100</dd>', $body);
        $this->assertStringContainsString('1 of 100', $body);
        $this->assertStringContainsString('Google: Slowed a lot', $body);
        $this->assertStringContainsString('Listed on zen', $body);
        $this->assertStringContainsString('zen.spamhaus.org', $body);
        $this->assertStringContainsString('Listed', $body);
        $this->assertStringContainsString('Google Postmaster', $body);
        $this->assertStringContainsString('0.2%', $body);
    }

    public function test_the_log_reader_and_newest_event_come_from_the_database(): void
    {
        $this->db->query("INSERT INTO log_offsets (path, inode, offset, updated_at) VALUES ('/var/log/mail.log', 1, 10, '2026-11-07 05:00:00')");
        $id = $this->seedMessage('pub-l', 'a@dest.test');
        $this->seedEvent($id, 'delivered', '250 ok');
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('2026-11-07 05:00:00 UTC', $body);
        $this->assertStringContainsString('mail.log', $body);
        $this->assertStringNotContainsString('/var/log', $body, 'only the file name');
        $this->assertStringContainsString('Delivered for x@dest.test', $body);
    }

    public function test_limits_are_read_only_and_listed_per_key(): void
    {
        $this->key('Website', 1, 250);
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('Website', $body);
        $this->assertStringContainsString('250 a day, only for example.com', $body);
        $this->assertSame(0, substr_count($body, 'name="daily_limit"'));
    }

    public function test_resume_lifts_a_paused_domain_and_a_paused_key(): void
    {
        $this->db->query("UPDATE domains SET paused_at = '2026-11-07 00:00:00', paused_reason = 'Bounce rate 12 percent' WHERE id = 1");
        $this->key('Website', null, 5);
        $this->db->query("UPDATE api_keys SET paused_at = '2026-11-07 00:00:00', paused_reason = 'Complaints'");
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('Bounce rate 12 percent', $body);
        $this->assertSame(2, substr_count($body, '>Resume</button>'));

        $this->admin->postWithToken('/settings/resume', ['kind' => 'domain', 'id' => '1']);
        $this->assertNull($this->db->one('SELECT paused_at FROM domains WHERE id = 1')['paused_at']);
        $this->assertStringContainsString('example.com is sending again', $this->ok($this->admin->get('/settings')));
        $this->admin->postWithToken('/settings/resume', ['kind' => 'key', 'id' => '1']);
        $this->assertNull($this->db->one('SELECT paused_at FROM api_keys WHERE id = 1')['paused_at']);
    }

    public function test_resume_refuses_junk_and_a_sender_that_was_not_paused(): void
    {
        $this->admin->postWithToken('/settings/resume', ['kind' => 'table', 'id' => '1']);
        $this->assertStringContainsString('no longer exists', $this->ok($this->admin->get('/settings')));
        $this->admin->postWithToken('/settings/resume', ['kind' => 'domain', 'id' => '1']);
        $this->assertStringContainsString('was not paused', $this->ok($this->admin->get('/settings')));
    }

    public function test_run_all_checks_with_the_server_unconfigured_skips_with_a_plain_reason(): void
    {
        $this->useServices(['server_ip' => '', 'helo_name' => '']);
        $this->admin->postWithToken('/settings/checks');
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('server_ip or helo_name not set', $body);
        $this->assertStringNotContainsString('failed:', $body);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM dns_checks')['n']);
    }

    public function test_warm_up_shows_the_cap_the_send_path_enforces_when_none_is_stored(): void
    {
        $this->assertStringContainsString('<dd>' . \App\Ops\WarmUp::DEFAULT_START . '</dd>', $this->ok($this->admin->get('/settings')));
    }

    public function test_run_all_checks_runs_server_domain_and_blocklist_checks_now(): void
    {
        $this->admin->postWithToken('/settings/checks');
        $this->assertGreaterThan(0, (int) $this->db->one('SELECT COUNT(*) n FROM dns_checks WHERE domain_id IS NULL')['n'], 'server checks stored');
        $this->assertGreaterThan(0, (int) $this->db->one('SELECT COUNT(*) n FROM dns_checks WHERE domain_id IS NOT NULL')['n'], 'domain checks stored');
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('server checks:', $body);
        $this->assertStringContainsString('Forward DNS', $body, 'a stored server verdict is listed');
    }

    public function test_run_all_checks_stops_starting_domain_checks_before_the_web_request_would_time_out(): void
    {
        foreach (['a.slow.test', 'b.slow.test', 'c.slow.test'] as $name) {
            $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES (?, ?, 'pending', '2026-01-01 00:00:00')", [$name, "b.$name"]);
        }
        // Each lookup under these names takes 30 seconds on the fake clock, like a dead name server.
        $now = 1_800_000_000;
        $inner = (new \App\Tests\Dns\FakeZone())->resolver();
        $slow = new \App\Dns\Resolver(function (string $name, string $type) use (&$now, $inner): array {
            if (str_ends_with($name, '.slow.test')) $now += 30;
            return $inner->query($name, $type);
        });
        $this->useServices([], ['resolver' => $slow, 'clock' => function () use (&$now) { return $now; }]);
        $checked = fn (): array => array_column($this->db->all('SELECT DISTINCT d.name FROM dns_checks c JOIN domains d ON d.id = c.domain_id ORDER BY d.name'), 'name');

        $this->admin->postWithToken('/settings/checks');
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('3 of 5 domains checked', $body);
        $this->assertStringContainsString('blocklist check:', $body);
        $this->assertSame(['a.slow.test', 'example.com', 'newsletter.test'], $checked());

        // The next press starts with the domains that have waited longest, so none is skipped for ever.
        $this->admin->postWithToken('/settings/checks');
        $this->assertSame(['a.slow.test', 'b.slow.test', 'example.com', 'newsletter.test'], $checked());
    }

    public function test_run_all_checks_stops_asking_blocklists_before_the_web_request_would_time_out(): void
    {
        // Each list takes 30 seconds to answer on the fake clock.
        $now = 1_800_000_000;
        $asked = [];
        $inner = (new \App\Tests\Dns\FakeZone())->resolver();
        $slow = new \App\Dns\Resolver(function (string $name, string $type) use (&$now, &$asked, $inner): array {
            if (str_ends_with($name, '.slow.test') && $type === 'A') {
                $now += 30;
                $asked[] = substr($name, strlen('10.2.0.192.'));
            }
            return $inner->query($name, $type);
        });
        $this->useServices(
            ['blocklist_zones' => ['one.slow.test', 'two.slow.test', 'three.slow.test']],
            ['resolver' => $slow, 'clock' => function () use (&$now) { return $now; }],
        );

        $this->admin->postWithToken('/settings/checks');
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('2 not checked, out of time', $body);
        $this->assertSame(['one.slow.test'], $asked);

        // The next press starts with a list that has not been asked yet.
        $this->admin->postWithToken('/settings/checks');
        $this->assertSame(['one.slow.test', 'two.slow.test'], $asked);
    }
}
