<?php // tests/Ops/CronTest.php
namespace App\Tests\Ops;
use App\Ops\{Cron, Services};
use App\Tests\Dns\FakeZone;

final class CronTest extends OpsTestCase
{
    /** @var list<string> */
    private array $log = [];

    private function cron(array $tasks): Cron
    {
        return new Cron($tasks, $this->alerts, function (string $line): void { $this->log[] = $line; });
    }

    public function test_one_failing_job_does_not_stop_the_rest_and_exit_code_is_1(): void
    {
        $ran = [];
        $code = $this->cron(['t' => [
            'first' => function () use (&$ran) { $ran[] = 'first'; return 'fine'; },
            'boom' => function () { throw new \RuntimeException("it broke\nbadly"); },
            'last' => function () use (&$ran) { $ran[] = 'last'; return null; },
        ]])->run('t');
        $this->assertSame(1, $code);
        $this->assertSame(['first', 'last'], $ran);
        $this->assertCount(3, $this->log);
        $this->assertMatchesRegularExpression('/^t first ok \d+\.\d\ds \(fine\)$/', $this->log[0]);
        $this->assertMatchesRegularExpression('/^t boom failed \d+\.\d\ds \(RuntimeException: it broke badly\)$/', $this->log[1]);
        $this->assertMatchesRegularExpression('/^t last ok /', $this->log[2]);
        $this->assertStringContainsString('boom', $this->emails()[0]);
    }

    public function test_an_error_not_just_an_exception_is_caught(): void
    {
        $code = $this->cron(['t' => ['a' => fn() => intdiv(1, 0), 'b' => fn() => 'ok']])->run('t');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('t b ok', $this->log[1]);
    }

    public function test_a_job_that_recovers_sends_a_recovered_note(): void
    {
        $fail = true;
        $c = $this->cron(['t' => ['flaky' => function () use (&$fail) { if ($fail) throw new \RuntimeException('x'); }]]);
        $c->run('t');
        $fail = false;
        $this->now += 3600;
        $this->assertSame(0, $c->run('t'));
        $this->assertStringContainsString('Recovered', $this->emails()[1]);
    }

    public function test_an_unknown_task_returns_2(): void
    {
        $this->assertSame(2, $this->cron(['t' => []])->run('nope'));
        $this->assertStringContainsString('unknown task', $this->log[0]);
    }

    public function test_a_broken_alert_layer_does_not_stop_jobs(): void
    {
        $this->db->query('DROP TABLE alerts');
        $ran = 0;
        $code = $this->cron(['t' => ['a' => function () { throw new \Exception('x'); }, 'b' => function () use (&$ran) { $ran++; }]])->run('t');
        $this->assertSame(1, $code);
        $this->assertSame(1, $ran);
    }

    /** The real task lists, with a resolver that fails, still run every job. */
    private function services(array $k = []): Services
    {
        $zone = new FakeZone();
        $cfg = ['kipsend' => $k + [
            'server_ip' => '192.0.2.10', 'helo_name' => 'mail.example.com', 'alert_email' => 'owner@example.net',
            'alert_from' => 'alerts@mail.example.com', 'alert_webhook_url' => '', 'postfix_dir' => $this->spool . '/pf',
            'retention_days' => 30, 'warmup_start' => 50, 'warmup_max' => 20000, 'breaker' => [], 'spamhaus_dqs_key' => '',
            'blocklist_zones' => \App\Ops\Blocklists::DEFAULT_ZONES, 'blocklist_removal_urls' => [],
        ]];
        return new Services($this->db, $cfg, [
            'resolver' => $zone->resolver(), 'clock' => fn() => $this->now, 'http' => fn() => 200,
            'sendmail' => new \App\Mail\Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'),
        ]);
    }

    public function test_every_real_task_lists_its_jobs(): void
    {
        $t = $this->services()->tasks();
        $this->assertSame(['purge_suppressions', 'suppress_map', 'bounce_domains', 'sender_domains', 'purge_dns_cache', 'circuit_breaker', 'throttle', 'blocklist_recheck', 'reconcile_queued', 'purge_idempotency'], array_keys($t['hourly']));
        $this->assertSame(['domain_checks', 'server_checks'], array_keys($t['sixhourly']));
        $this->assertSame(['blocklist_check', 'postmaster_google', 'postmaster_snds', 'warmup_advance', 'retention', 'database_maintenance', 'digest'], array_keys($t['daily']));
    }

    public function test_database_maintenance_waits_for_sunday(): void
    {
        $job = $this->services()->tasks()['daily']['database_maintenance'];
        $this->now = strtotime('2026-11-07 12:00:00 UTC'); // Saturday
        $this->assertSame('skipped, runs on Sundays', $job());
        $this->now = strtotime('2026-11-08 12:00:00 UTC'); // Sunday; the in-memory test database has no file
        $this->assertSame('skipped, no database file', $job());
    }

    public function test_database_maintenance_runs_pragma_optimize_every_day_not_only_on_sunday(): void
    {
        $job = $this->services()->tasks()['daily']['database_maintenance'];
        $seen = [];
        $this->db->onQuery(function (string $q) use (&$seen): void { $seen[] = $q; });
        $this->now = strtotime('2026-11-07 12:00:00 UTC'); // Saturday
        $this->assertSame('skipped, runs on Sundays', $job());
        $this->db->onQuery(static fn () => null);
        $this->assertContains('PRAGMA optimize', $seen);
    }

    public function test_the_hourly_task_runs_all_ten_jobs_even_when_one_table_is_gone(): void
    {
        $this->db->query('DROP TABLE dns_cache');
        $svc = $this->services();
        $code = (new Cron($svc->tasks(), $svc->alerts(), function (string $l): void { $this->log[] = $l; }))->run('hourly');
        $this->assertSame(1, $code);
        $this->assertCount(10, $this->log);
        $this->assertStringContainsString('hourly purge_dns_cache failed', $this->log[4]);
        $this->assertStringContainsString('hourly blocklist_recheck ok', $this->log[7]);
    }

    public function test_the_daily_task_runs_every_job_and_sends_the_digest(): void
    {
        $this->msg($this->stamp(-31 * 86400));
        $svc = $this->services();
        $code = (new Cron($svc->tasks(), $svc->alerts(), function (string $l): void { $this->log[] = $l; }))->run('daily');
        $this->assertSame(0, $code, implode("\n", $this->log));
        $this->assertCount(7, $this->log);
        $this->assertStringContainsString('daily postmaster_google ok', $this->log[1]);
        $this->assertStringContainsString('skipped: not configured', $this->log[2]);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM messages')['n'], 'retention ran');
        $this->assertStringContainsString('Daily summary', implode("\n", $this->emails()));
    }

    public function test_unset_server_settings_make_jobs_skip_instead_of_fail(): void
    {
        $svc = $this->services(['server_ip' => '', 'helo_name' => '', 'alert_email' => '']);
        $out = [];
        $code = (new Cron($svc->tasks(), null, function (string $l) use (&$out): void { $out[] = $l; }))->run('sixhourly');
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertStringContainsString('skipped', implode("\n", $out));
    }
}
