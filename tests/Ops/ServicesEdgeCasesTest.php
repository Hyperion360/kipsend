<?php // tests/Ops/ServicesEdgeCasesTest.php
namespace App\Tests\Ops;
use App\Dns\Records;
use App\Mail\{Sendmail, SuppressMap};
use App\Ops\{Services, Settings};
use App\Tests\Dns\FakeZone;

/** The wiring layer: config parsing, skip rules, the postmap decision, schedule gates and DNS alert levels. */
final class ServicesEdgeCasesTest extends OpsTestCase
{
    /** @var list<list<string>> */
    private array $shellCalls = [];
    private array $shellAnswer = ['code' => 0, 'out' => ''];
    private FakeZone $zone;

    private function services(array $k = [], array $deps = [], array $root = []): Services
    {
        $this->zone ??= new FakeZone();
        $cfg = $root + ['kipsend' => $k + [
            'server_ip' => '192.0.2.10', 'helo_name' => 'mail.example.com', 'alert_email' => 'owner@example.net',
            'alert_from' => 'alerts@mail.example.com', 'alert_webhook_url' => '', 'postfix_dir' => $this->spool . '/pf',
            'dkim_dir' => $this->spool . '/dkim', 'retention_days' => 30, 'warmup_start' => 50, 'breaker' => [],
            'blocklist_zones' => \App\Ops\Blocklists::DEFAULT_ZONES, 'blocklist_removal_urls' => [],
        ]];
        return new Services($this->db, $cfg, $deps + [
            'resolver' => $this->zone->resolver(), 'clock' => fn () => $this->now, 'http' => fn () => 200,
            'sendmail' => new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'),
            'shell' => function (array $argv): array { $this->shellCalls[] = $argv; return $this->shellAnswer; },
        ]);
    }

    private function job(Services $s, string $schedule, string $name): ?string { return $s->tasks()[$schedule][$name](); }

    private function alertState(string $key): ?string { return $this->db->one('SELECT state FROM alerts WHERE "key" = ?', [$key])['state'] ?? null; }

    /** Publishes every domain-level record the page would tell the operator to publish, except the checks named in $skip. */
    private function publish(array $skip = []): void
    {
        $d = $this->db->one("SELECT * FROM domains WHERE name = 'example.com'");
        $s = $this->services();
        $s->dkim()->generate((int) $d['id'], 'example.com', 'ks1');
        $s->dkim()->activate((int) $d['id'], 'ks1');
        $keys = $s->dkim()->forDomain((int) $d['id']);
        foreach (Records::for($d, $keys, '192.0.2.10', 'mail.example.com') as $r) {
            if (in_array($r['check'], $skip, true) || $r['type'] === 'PTR') continue;
            $v = $r['check'] === 'dmarc' ? preg_replace('/\bp=none\b/', 'p=quarantine', $r['value']) : $r['value'];
            $this->zone->zone[rtrim(strtolower($r['host']), '.')][$r['type']][] = $v;
        }
    }

    public function test_the_internal_alert_flag_reads_only_real_yeses(): void
    {
        $blocked = fn (array $k) => str_contains(implode(' ', $this->services($k + ['alert_webhook_url' => 'http://127.0.0.1:9/x', 'alert_email' => ''])->notifier()->send('s', 'b')['errors']), 'blocked');
        foreach ([true, '1', 'true', 'TRUE', ' yes ', 'On'] as $v) $this->assertFalse($blocked(['alert_allow_internal' => $v]), var_export($v, true));
        foreach ([false, '0', '', 'no', 'off', 'false', 'enabled', 'y'] as $v) $this->assertTrue($blocked(['alert_allow_internal' => $v]), var_export($v, true));
    }

    public function test_the_environment_flag_is_used_only_when_the_config_key_is_absent(): void
    {
        putenv('KIPSEND_ALERT_ALLOW_INTERNAL=yes');
        try {
            $k = ['alert_webhook_url' => 'http://127.0.0.1:9/x', 'alert_email' => ''];
            $this->assertStringNotContainsString('blocked', implode(' ', $this->services($k)->notifier()->send('s', 'b')['errors']));
            $this->assertStringContainsString('blocked', implode(' ', $this->services($k + ['alert_allow_internal' => false])->notifier()->send('s', 'b')['errors']), 'the config key wins');
        } finally {
            putenv('KIPSEND_ALERT_ALLOW_INTERNAL');
        }
    }

    public function test_the_schedules_and_job_names_are_stable(): void
    {
        $t = $this->services()->tasks();
        $this->assertSame(['hourly', 'sixhourly', 'daily'], array_keys($t));
        $this->assertSame(['purge_suppressions', 'suppress_map', 'bounce_domains', 'sender_domains', 'purge_dns_cache', 'circuit_breaker', 'throttle', 'blocklist_recheck', 'reconcile_queued', 'purge_idempotency'], array_keys($t['hourly']));
        $this->assertSame(['domain_checks', 'server_checks'], array_keys($t['sixhourly']));
    }

    public function test_services_are_built_once_and_shared(): void
    {
        $s = $this->services();
        $this->assertSame($s->alerts(), $s->alerts());
        $this->assertSame($s->notifier(), $s->notifier());
        $this->assertSame($s->checkRunner(), $s->checkRunner());
    }

    public function test_setting_server_and_dns_configured_report_the_config_plainly(): void
    {
        $s = $this->services(['custom' => 'x']);
        $this->assertSame('x', $s->setting('custom'));
        $this->assertSame('fallback', $s->setting('missing', 'fallback'));
        $this->assertSame(['ip' => '192.0.2.10', 'helo' => 'mail.example.com'], $s->server());
        $this->assertTrue($s->dnsConfigured());
        $this->assertFalse($this->services(['server_ip' => ''])->dnsConfigured());
        $this->assertFalse($this->services(['helo_name' => ''])->dnsConfigured());
        $this->assertSame(['ip' => '', 'helo' => ''], (new Services($this->db, ['kipsend' => ['dkim_dir' => 'x']]))->server());
    }

    public function test_dns_jobs_and_blocklist_jobs_skip_when_the_server_is_not_described(): void
    {
        $s = $this->services(['server_ip' => '', 'helo_name' => '']);
        $this->assertSame('skipped, server_ip or helo_name not set', $this->job($s, 'sixhourly', 'domain_checks'));
        $this->assertSame('skipped, server_ip or helo_name not set', $this->job($s, 'sixhourly', 'server_checks'));
        $this->assertSame('skipped, server_ip not set', $this->job($s, 'hourly', 'blocklist_recheck'));
        $this->assertSame('skipped, server_ip not set', $this->job($s, 'daily', 'blocklist_check'));
    }

    public function test_a_domain_with_nothing_published_is_a_failure_alert_once_and_a_pending_domain_stays_silent(): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('new.test','b.new.test','pending','2026-01-01 00:00:00')");
        $s = $this->services();
        $this->assertSame('2 domains checked', $this->job($s, 'sixhourly', 'domain_checks'));
        $this->assertSame('fail', $this->alertState('dns:example.com'));
        $this->assertNull($this->alertState('dns:new.test'), 'a domain still being set up must not page anyone');
        $mails = count($this->emails());
        $this->job($s, 'sixhourly', 'domain_checks');
        $this->assertCount($mails, $this->emails(), 'the same problem is not repeated');
        $this->assertStringContainsString('DNS for example.com is broken', implode("\n", $this->emails()));
    }

    public function test_only_a_dmarc_gap_is_a_warning_and_publishing_it_clears_to_ok_with_a_recovery_note(): void
    {
        $this->publish(['dmarc']);
        $s = $this->services();
        $this->job($s, 'sixhourly', 'domain_checks');
        $this->assertSame('warn', $this->alertState('dns:example.com'));
        $this->assertStringContainsString('needs attention', implode("\n", $this->emails()));
        $this->zone->zone['_dmarc.example.com']['TXT'] = ['v=DMARC1; p=quarantine; rua=mailto:d@example.com'];
        $this->now += 3600;
        $this->job($s, 'sixhourly', 'domain_checks');
        $this->assertSame('ok', $this->alertState('dns:example.com'));
    }

    public function test_a_lookup_that_cannot_finish_says_nothing(): void
    {
        $this->publish();
        $s = $this->services();
        $this->job($s, 'sixhourly', 'domain_checks');
        $this->assertSame('ok', $this->alertState('dns:example.com'));
        $mails = count($this->emails());
        $this->zone->zone['example.com']['TXT'] = 'timeout';
        $this->zone->zone['_dmarc.example.com']['TXT'] = 'timeout';
        $this->now += 3600;
        $this->job($s, 'sixhourly', 'domain_checks');
        $this->assertSame('ok', $this->alertState('dns:example.com'), 'a flaky resolver does not flip the state');
        $this->assertCount($mails, $this->emails());
    }

    public function test_one_domain_that_throws_does_not_stop_the_others_and_all_errors_are_reported(): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('second.test','b.second.test','active','2026-01-01 00:00:00')");
        $boom = new \App\Dns\Resolver(function (string $n, string $t): array {
            if (str_contains($n, 'example.com')) throw new \RuntimeException('resolver down');
            return ['status' => 'nxdomain', 'records' => []];
        });
        $s = $this->services([], ['resolver' => $boom]);
        try {
            $this->job($s, 'sixhourly', 'domain_checks');
            $this->fail('expected the failure to be raised after the loop');
        } catch (\RuntimeException $e) {
            $this->assertSame('example.com: resolver down', $e->getMessage());
        }
        $this->assertSame('fail', $this->alertState('dns:second.test'), 'the other domain was still checked and alerted');
    }

    public function test_server_checks_alert_per_check_and_count_the_results(): void
    {
        $note = $this->job($this->services(), 'sixhourly', 'server_checks');
        $this->assertMatchesRegularExpression('/^\d+ checks$/', $note);
        $this->assertNotNull($this->db->one("SELECT 1 FROM alerts WHERE \"key\" LIKE 'server:%'"));
    }

    public function test_postmap_is_skipped_without_a_binary_and_clears_the_dirty_flag(): void
    {
        (new Settings($this->db))->set(SuppressMap::DIRTY_KEY, '1');
        $note = $this->job($this->services(['postmap_bin' => '']), 'hourly', 'suppress_map');
        $this->assertStringContainsString('postmap skipped (postmap_bin not set)', $note);
        $this->assertNull((new Settings($this->db))->get(SuppressMap::DIRTY_KEY));
        $this->assertSame([], $this->shellCalls);
    }

    public function test_postmap_runs_when_the_file_changed_or_the_hash_file_is_missing_or_flagged_and_not_otherwise(): void
    {
        $s = $this->services(['postmap_bin' => '/usr/sbin/postmap']);
        $first = $this->job($s, 'hourly', 'suppress_map');
        $this->assertStringContainsString('file rewritten, postmap ran', $first);
        $this->assertSame([['/usr/sbin/postmap', 'hash:' . $this->spool . '/pf/' . SuppressMap::FILE]], $this->shellCalls);

        $this->shellCalls = [];
        $this->assertStringContainsString('file unchanged, postmap ran', $this->job($s, 'hourly', 'suppress_map'), 'the hash file was never built, so it is built now');
        $this->assertCount(1, $this->shellCalls);
    }

    public function test_postmap_failure_is_raised_trimmed_and_keeps_the_flag_for_the_next_run(): void
    {
        $s = $this->services(['postmap_bin' => '/usr/sbin/postmap']);
        (new Settings($this->db))->set(SuppressMap::DIRTY_KEY, '1');
        $this->shellAnswer = ['code' => 1, 'out' => "  postmap: fatal: " . str_repeat('x', 500)];
        try {
            $this->job($s, 'hourly', 'suppress_map');
            $this->fail('postmap failure must be raised');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('postmap failed: postmap: fatal: xxx', $e->getMessage());
            $this->assertLessThanOrEqual(strlen('postmap failed: ') + 300, strlen($e->getMessage()));
        }
        $this->assertNotNull((new Settings($this->db))->get(SuppressMap::DIRTY_KEY), 'still flagged so the next run retries');
    }

    public function test_a_flagged_list_and_an_unchanged_file_still_runs_postmap_once_then_stops(): void
    {
        $s = $this->services(['postmap_bin' => '/usr/sbin/postmap']);
        $this->job($s, 'hourly', 'suppress_map');
        file_put_contents($this->spool . '/pf/' . SuppressMap::FILE . '.db', 'x');
        $this->shellCalls = [];
        $this->assertStringContainsString('postmap not needed', (string) $this->job($s, 'hourly', 'suppress_map'));
        (new Settings($this->db))->set(SuppressMap::DIRTY_KEY, '1');
        $this->assertStringContainsString('postmap ran', (string) $this->job($s, 'hourly', 'suppress_map'));
        $this->assertCount(1, $this->shellCalls);
        $this->assertNull((new Settings($this->db))->get(SuppressMap::DIRTY_KEY));
    }

    public function test_postfix_helper_jobs_skip_without_a_directory(): void
    {
        $s = $this->services(['postfix_dir' => '']);
        $this->assertSame('skipped, postfix_dir not set', $this->job($s, 'hourly', 'suppress_map'));
        $this->assertSame('skipped, postfix_dir not set', $this->job($s, 'hourly', 'bounce_domains'));
    }

    public function test_bounce_domains_report_count_then_unchanged(): void
    {
        $s = $this->services();
        $this->assertSame('1 domains, file rewritten', $this->job($s, 'hourly', 'bounce_domains'));
        $this->assertSame('1 domains, file unchanged', $this->job($s, 'hourly', 'bounce_domains'));
    }

    public function test_the_dns_cache_purge_keeps_exactly_a_day_and_removes_older(): void
    {
        $this->db->query('DELETE FROM dns_cache');
        $cols = array_column($this->db->all('PRAGMA table_info(dns_cache)'), 'name');
        $ins = fn (string $name, int $age) => $this->db->query('INSERT INTO dns_cache (' . implode(',', $cols) . ') VALUES (' . implode(',', array_map(fn ($c) => $c === 'checked_at' ? "'" . gmdate('Y-m-d H:i:s', $this->now - $age) . "'" : "'$name'", $cols)) . ')');
        $ins('young', 86399);
        $ins('edge', 86400);
        $ins('old', 86401);
        $this->assertSame('1 removed', $this->job($this->services(), 'hourly', 'purge_dns_cache'));
        $this->assertSame(2, (int) $this->db->one('SELECT COUNT(*) n FROM dns_cache')['n']);
    }

    public function test_the_hourly_purge_removes_idempotency_keys_older_than_a_day(): void
    {
        $ins = fn (string $k, int $age) => $this->db->query('INSERT INTO idempotency_keys (api_key_id, idem_key, request_hash, created_at) VALUES (1, ?, ?, ?)', [$k, 'h', gmdate('Y-m-d H:i:s', $this->now - $age)]);
        $ins('young', 86399);
        $ins('edge', 86400);
        $ins('old', 86401);
        $this->assertSame('1 removed', $this->job($this->services(), 'hourly', 'purge_idempotency'));
        $this->assertSame(2, (int) $this->db->one('SELECT COUNT(*) n FROM idempotency_keys')['n']);
    }

    public function test_database_maintenance_runs_the_file_upkeep_only_on_sundays_utc(): void
    {
        $s = $this->services();
        foreach (['2026-11-07 23:59:59' => 'skipped, runs on Sundays', '2026-11-08 00:00:00' => 'skipped, no database file',
                  '2026-11-08 23:59:59' => 'skipped, no database file', '2026-11-09 00:00:00' => 'skipped, runs on Sundays'] as $at => $want) {
            $this->now = strtotime($at . ' UTC');
            $this->assertSame($want, $this->job($s, 'daily', 'database_maintenance'), $at);
        }
    }

    public function test_database_maintenance_uses_the_file_from_the_dsn_and_the_configured_minimum(): void
    {
        $this->now += 86400;
        $file = $this->spool . '/main.sqlite';
        file_put_contents($file, '');
        $s = $this->services(['maintenance_min_bytes' => 5], [], ['db' => ['dsn' => 'sqlite:' . $file]]);
        $this->assertSame('skipped, database is 0 MB, under 0 MB', $this->job($s, 'daily', 'database_maintenance'));
        $s = $this->services([], [], ['db' => ['dsn' => 'sqlite::memory:']]);
        $this->assertSame('skipped, no database file', $this->job($s, 'daily', 'database_maintenance'));
        $s = $this->services([], [], ['db' => ['dsn' => 'mysql:host=x']]);
        $this->assertSame('skipped, no database file', $this->job($s, 'daily', 'database_maintenance'));
        $s = $this->services([], [], ['db' => ['dsn' => 'sqlite:']]);
        $this->assertSame('skipped, no database file', $this->job($s, 'daily', 'database_maintenance'));
    }

    public function test_the_digest_needs_an_address_and_raises_when_sendmail_refuses(): void
    {
        $this->assertSame('skipped, alert_email not set', $this->job($this->services(['alert_email' => '']), 'daily', 'digest'));
        $this->assertSame('sent', $this->job($this->services(), 'daily', 'digest'));
        $bad = $this->services([], ['sendmail' => new Sendmail('/nonexistent/sendmail')]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the digest email could not be handed to sendmail: email: ');
        $this->job($bad, 'daily', 'digest');
    }

    public function test_retention_honours_the_configured_days_to_the_boundary(): void
    {
        $this->msg($this->stamp(-10 * 86400 - 1));
        $this->msg($this->stamp(-10 * 86400 + 60));
        $note = $this->job($this->services(['retention_days' => 10]), 'daily', 'retention');
        $this->assertStringStartsWith('1 messages, ', $note);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM messages')['n']);
    }

    public function test_the_breaker_and_throttle_jobs_report_in_plain_counts(): void
    {
        $s = $this->services();
        $this->assertSame('0 paused', $this->job($s, 'hourly', 'circuit_breaker'));
        $this->assertIsString($this->job($s, 'hourly', 'throttle'));
        $this->assertSame('0 removed', $this->job($s, 'hourly', 'purge_suppressions'));
    }

    public function test_the_reputation_jobs_are_skipped_not_failed_when_unconfigured(): void
    {
        $s = $this->services();
        $this->assertSame('skipped: not configured', $this->job($s, 'daily', 'postmaster_google'));
        $this->assertSame('skipped: not configured', $this->job($s, 'daily', 'postmaster_snds'));
    }

    public function test_credentials_from_config_switch_the_reputation_clients_on(): void
    {
        $s = $this->services(['gpt_client_id' => 'a', 'gpt_client_secret' => 'b', 'gpt_refresh_token' => 'c', 'snds_key' => 'k']);
        $this->assertTrue($s->googlePostmaster()->configured());
        $this->assertTrue($s->snds()->configured());
        $this->assertFalse($this->services(['gpt_client_id' => 'a'])->googlePostmaster()->configured());
    }
}
