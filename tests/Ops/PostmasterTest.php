<?php // tests/Ops/PostmasterTest.php
namespace App\Tests\Ops;
use App\Ops\{Cron, Digest, Services, WarmUp};
use App\Ops\Postmaster\{GooglePostmaster, Snds};

/** Google Postmaster Tools and Microsoft SNDS pulls, with a fake HTTP client that records requests. */
final class PostmasterTest extends OpsTestCase
{
    /** @var list<array{method:string,url:string,headers:list<string>,body:?string}> */
    private array $calls = [];
    /** @var list<array{status:int,body:string,error:?string}> */
    private array $replies = [];

    private function fetch(): \Closure
    {
        return function (string $method, string $url, array $headers, ?string $body, int $timeout): array {
            $this->calls[] = compact('method', 'url', 'headers', 'body');
            return array_shift($this->replies) ?? ['status' => 500, 'body' => '', 'error' => null];
        };
    }

    private function reply(int $status, array|string $body): void
    {
        $this->replies[] = ['status' => $status, 'body' => is_array($body) ? json_encode($body) : $body, 'error' => null];
    }

    private function google(string $secret = 's3'): GooglePostmaster
    {
        return new GooglePostmaster($this->db, $this->alerts, $this->fetch(), 'cid', $secret, 'rtok', fn() => $this->now);
    }

    private function stat(string $day, string $rep = 'HIGH', float $spam = 0.0002, array $ips = [['reputation' => 'HIGH', 'ipCount' => '1']]): array
    {
        return ['name' => "domains/example.com/trafficStats/$day", 'domainReputation' => $rep, 'userReportedSpamRatio' => $spam,
            'dkimSuccessRatio' => 1.0, 'spfSuccessRatio' => 0.99, 'dmarcSuccessRatio' => 0.98, 'ipReputations' => $ips];
    }

    public function test_google_is_skipped_silently_without_credentials(): void
    {
        $this->assertSame('skipped: not configured', $this->google('')->run());
        $this->assertSame([], $this->calls);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM postmaster_stats')['n']);
    }

    public function test_google_stores_a_row_per_day_and_stays_quiet_when_healthy(): void
    {
        $this->reply(200, ['access_token' => 'at']);
        $this->reply(200, ['trafficStats' => [$this->stat('20261106'), $this->stat('20261105', 'HIGH', 0.0001, [['reputation' => 'HIGH'], ['reputation' => 'MEDIUM']])]]);
        $this->assertSame('2 days stored', $this->google()->run());

        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertSame(GooglePostmaster::TOKEN_URL, $this->calls[0]['url']);
        $this->assertStringContainsString('grant_type=refresh_token', (string) $this->calls[0]['body']);
        $this->assertStringContainsString('/v1/domains/example.com/trafficStats?', $this->calls[1]['url']);
        $this->assertContains('Authorization: Bearer at', $this->calls[1]['headers']);

        $r = $this->db->one("SELECT * FROM postmaster_stats WHERE source = 'google' AND day = '2026-11-05'");
        $this->assertSame(['MEDIUM', 'HIGH', 0.0001, 1.0, 0.99, 0.98], [$r['ip_reputation'], $r['domain_reputation'], (float) $r['spam_rate'], (float) $r['auth_dkim'], (float) $r['auth_spf'], (float) $r['auth_dmarc']]);
        $this->assertSame('example.com', $r['domain']);
        $this->assertStringContainsString('MEDIUM', $r['raw']);
        $this->assertSame([], $this->emails());
    }

    public function test_a_repeat_pull_replaces_the_day_instead_of_duplicating(): void
    {
        foreach ([0.0002, 0.0004] as $spam) {
            $this->reply(200, ['access_token' => 'at']);
            $this->reply(200, ['trafficStats' => [$this->stat('20261106', 'HIGH', $spam)]]);
            $this->google()->run();
        }
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM postmaster_stats')['n']);
        $this->assertSame(0.0004, (float) $this->db->one('SELECT spam_rate FROM postmaster_stats')['spam_rate']);
    }

    public function test_low_or_bad_reputation_and_high_spam_alert_once_then_recover(): void
    {
        $run = function (string $rep, float $spam): void {
            $this->reply(200, ['access_token' => 'at']);
            $this->reply(200, ['trafficStats' => [$this->stat('20261106', $rep, $spam)]]);
            $this->google()->run();
        };
        $run('LOW', 0.0002);
        $this->assertCount(1, $this->emails());
        $this->assertStringContainsString('LOW', $this->emails()[0]);
        $run('LOW', 0.0002);                      // same state: silence
        $this->assertCount(1, $this->emails());
        $run('BAD', 0.0002);                      // worse: speaks again
        $this->assertCount(2, $this->emails());
        $run('HIGH', 0.0002);                     // recovered
        $this->assertCount(3, $this->emails());
        $this->assertStringContainsString('Recovered', $this->emails()[2]);
        $run('HIGH', 0.0015);                     // spam over 0.1 percent
        $this->assertCount(4, $this->emails());
        $this->assertStringContainsString('0.15 percent', $this->emails()[3]);
        $this->assertStringContainsString('docs/blocklist-runbook.md', $this->emails()[3]);
    }

    public function test_an_unregistered_domain_is_skipped_and_a_dead_refresh_token_fails_without_echoing_secrets(): void
    {
        $this->reply(200, ['access_token' => 'at']);
        $this->reply(404, '{}');
        $this->assertStringContainsString('not registered', $this->google()->run());

        $this->reply(400, '{"error":"invalid_grant","refresh_token":"rtok"}');
        try {
            $this->google()->run();
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 400', $e->getMessage());
            $this->assertStringNotContainsString('rtok', $e->getMessage());
        }
    }

    private const SNDS_CSV = "192.0.2.10,11/6/2026 10:00 PM,11/7/2026 10:00 PM,1200,1100,1000,GREEN,< 0.1%,11/6/2026 10:00 PM,11/7/2026 10:00 PM,0,mail.example.com,,\n"
        . "192.0.2.11,11/6/2026 10:00 PM,11/7/2026 10:00 PM,300,290,280,YELLOW,0.4%,,,0,mail.example.com,,\n";

    private function snds(string $key = 'SECRETKEY'): Snds { return new Snds($this->db, $this->alerts, $this->fetch(), $key, fn() => $this->now); }

    public function test_snds_is_skipped_without_a_key(): void
    {
        $this->assertSame('skipped: not configured', $this->snds('')->run());
        $this->assertSame([], $this->calls);
    }

    public function test_snds_parses_stores_and_alerts_on_yellow_only(): void
    {
        $this->reply(200, self::SNDS_CSV);
        $this->assertSame('2 IP rows stored', $this->snds()->run());
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertStringContainsString('data.aspx?key=SECRETKEY', $this->calls[0]['url']);
        $rows = $this->db->all("SELECT domain, day, domain_reputation, spam_rate FROM postmaster_stats WHERE source = 'snds' ORDER BY domain");
        $this->assertSame(['192.0.2.10', '2026-11-07', 'GREEN'], [$rows[0]['domain'], $rows[0]['day'], $rows[0]['domain_reputation']]);
        $this->assertSame(0.001, (float) $rows[0]['spam_rate']);
        $emails = $this->emails();
        $this->assertCount(1, $emails);
        $this->assertStringContainsString('192.0.2.11', $emails[0]);
        $this->assertStringContainsString('YELLOW', $emails[0]);
        $this->assertStringNotContainsString('SECRETKEY', $emails[0]);
    }

    public function test_snds_alerts_on_red_and_on_any_trap_hit_even_when_green(): void
    {
        $this->reply(200, "192.0.2.10,a,11/7/2026 10:00 PM,1,1,1,RED,2%,,,0,h,,\n192.0.2.12,a,11/7/2026 10:00 PM,1,1,1,GREEN,0.1%,,,3,h,,\n");
        $this->snds()->run();
        $emails = implode("\n", $this->emails());
        $this->assertStringContainsString('192.0.2.10', $emails);
        $this->assertStringContainsString('Spam trap hits: 3', $emails);
        $this->assertCount(2, $this->emails());
    }

    public function test_snds_accepts_a_header_row_and_handles_empty_and_rejected_replies(): void
    {
        $this->reply(200, "IP address,Activity start,Activity end,RCPT commands,DATA commands,Message recipients,Filter result,Complaint rate,Trap hits\n192.0.2.10,a,11/7/2026 10:00 PM,1,1,1,RED,2%,0\n");
        $this->assertSame('1 IP rows stored', $this->snds()->run());
        $this->assertSame('RED', $this->db->one("SELECT domain_reputation r FROM postmaster_stats")['r']);

        $this->reply(200, '');
        $this->assertSame('no data yet', $this->snds()->run());

        $this->reply(403, 'no');
        try {
            $this->snds()->run();
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringNotContainsString('SECRETKEY', $e->getMessage());
        }
    }

    public function test_daily_cron_lists_both_jobs_and_they_report_skipped_when_unconfigured(): void
    {
        $services = new Services($this->db, ['kipsend' => ['sendmail' => dirname(__DIR__, 2) . '/bin/fake-sendmail']], ['clock' => fn() => $this->now]);
        $this->assertArrayHasKey('postmaster_google', $services->tasks()['daily']);
        $this->assertArrayHasKey('postmaster_snds', $services->tasks()['daily']);
        $lines = [];
        $cron = new Cron(['daily' => ['postmaster_google' => $services->tasks()['daily']['postmaster_google'], 'postmaster_snds' => $services->tasks()['daily']['postmaster_snds']]], null, function (string $l) use (&$lines): void { $lines[] = $l; });
        $this->assertSame(0, $cron->run('daily'));
        $this->assertStringContainsString('skipped: not configured', $lines[0]);
        $this->assertStringContainsString('skipped: not configured', $lines[1]);
    }

    public function test_services_wires_config_keys_into_the_jobs(): void
    {
        $this->reply(200, self::SNDS_CSV);
        $services = new Services($this->db, ['kipsend' => ['sendmail' => dirname(__DIR__, 2) . '/bin/fake-sendmail', 'snds_key' => 'K']], ['clock' => fn() => $this->now, 'fetch' => $this->fetch()]);
        $this->assertSame('2 IP rows stored', $services->tasks()['daily']['postmaster_snds']());
    }

    public function test_digest_says_not_configured_or_shows_the_latest_readings(): void
    {
        $warm = new WarmUp($this->db, 50, 20000, fn() => $this->now);
        $off = (new Digest($this->db, $this->alerts, $warm, false, fn() => $this->now))->build()['body'];
        $this->assertStringContainsString('Reputation signals', $off);
        $this->assertStringContainsString('Gmail: not configured', $off);
        $this->assertStringContainsString('Microsoft: not configured', $off);

        $this->reply(200, self::SNDS_CSV);
        $this->snds()->run();
        $this->reply(200, ['access_token' => 'at']);
        $this->reply(200, ['trafficStats' => [$this->stat('20261106', 'LOW', 0.002)]]);
        $this->google()->run();
        $on = (new Digest($this->db, $this->alerts, $warm, false, fn() => $this->now, ['google' => true, 'snds' => true]))->build()['body'];
        $this->assertStringContainsString('Gmail, example.com (2026-11-06): reputation LOW, spam reports 0.2 percent', $on);
        $this->assertStringContainsString('Microsoft, 192.0.2.11 (2026-11-07): filter YELLOW', $on);
    }
}
