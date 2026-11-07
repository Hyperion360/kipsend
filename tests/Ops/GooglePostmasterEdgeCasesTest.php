<?php // tests/Ops/GooglePostmasterEdgeCasesTest.php
namespace App\Tests\Ops;
use App\Ops\Postmaster\GooglePostmaster;

/** Gmail Postmaster pulls: thresholds, paging, junk rows and failures that must not leak the credentials. */
final class GooglePostmasterEdgeCasesTest extends OpsTestCase
{
    /** @var list<array{method:string,url:string,headers:array,body:?string}> */
    private array $calls = [];
    /** @var list<array{status:int,body:string,error:?string}> answers handed out in order; the last repeats */
    private array $answers = [];

    private function http(): \Closure
    {
        return function (string $method, string $url, array $headers, ?string $body, int $timeout): array {
            $this->calls[] = compact('method', 'url', 'headers', 'body');
            return count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        };
    }

    private function reply(int $status, array|string $body, ?string $error = null): array
    {
        return ['status' => $status, 'body' => is_array($body) ? json_encode($body) : $body, 'error' => $error];
    }

    private function token(): array { return $this->reply(200, ['access_token' => 'AT-123']); }

    private function stat(string $day, array $extra = []): array
    {
        return $extra + ['name' => "domains/example.com/trafficStats/$day", 'domainReputation' => 'HIGH', 'userReportedSpamRatio' => 0.0002];
    }

    private function pull(array $stats, string $secret = 'sec'): string
    {
        $this->answers = [$this->token(), $this->reply(200, ['trafficStats' => $stats])];
        return $this->google($secret)->run();
    }

    private function google(string $secret = 'sec', string $id = 'cid', string $refresh = 'rt'): GooglePostmaster
    {
        return new GooglePostmaster($this->db, $this->alerts, $this->http(), $id, $secret, $refresh, fn () => $this->now);
    }

    private function alertState(): ?string
    {
        return $this->db->one("SELECT state FROM alerts WHERE \"key\" = 'postmaster:google:example.com'")['state'] ?? null;
    }

    public function test_each_missing_credential_switches_it_off_without_any_request(): void
    {
        foreach ([['', 'b', 'c'], ['a', '', 'c'], ['a', 'b', '']] as [$a, $b, $c]) {
            $g = new GooglePostmaster($this->db, $this->alerts, $this->http(), $a, $b, $c);
            $this->assertFalse($g->configured());
            $this->assertSame('skipped: not configured', $g->run());
        }
        $this->assertSame([], $this->calls);
    }

    public function test_no_active_domains_means_no_token_request(): void
    {
        $this->db->query("UPDATE domains SET status = 'disabled'");
        $this->answers = [$this->token()];
        $this->assertSame('no active domains', $this->google()->run());
        $this->assertSame([], $this->calls);
        $this->db->query("UPDATE domains SET status = 'pending'");
        $this->assertSame('no active domains', $this->google()->run());
    }

    public function test_the_spam_ratio_boundaries_are_strict_on_warn_and_inclusive_on_fail(): void
    {
        $cases = [[0.0001, 'ok'], [0.001, 'ok'], [0.0010001, 'warn'], [0.0029999, 'warn'], [0.003, 'fail'], [0.5, 'fail']];
        foreach ($cases as [$ratio, $want]) {
            $this->db->query('DELETE FROM alerts');
            $this->pull([$this->stat('20261106', ['userReportedSpamRatio' => $ratio])]);
            $this->assertSame($want, $this->alertState() ?? 'ok', (string) $ratio);
        }
    }

    public function test_reputation_alone_decides_when_there_is_no_spam_figure(): void
    {
        foreach (['BAD' => 'fail', 'LOW' => 'warn', 'MEDIUM' => 'ok', 'HIGH' => 'ok', 'REPUTATION_CATEGORY_UNSPECIFIED' => 'ok'] as $rep => $want) {
            $this->db->query('DELETE FROM alerts');
            $s = $this->stat('20261106', ['domainReputation' => $rep]);
            unset($s['userReportedSpamRatio']);
            $this->pull([$s]);
            $this->assertSame($want, $this->alertState() ?? 'ok', $rep);
        }
    }

    public function test_only_the_newest_day_drives_the_alert_even_when_older_days_were_bad(): void
    {
        $this->pull([$this->stat('20261104', ['domainReputation' => 'BAD']), $this->stat('20261106')]);
        $this->assertSame('ok', $this->alertState(), 'a recovered week is not an alarm');
        $this->pull([$this->stat('20261106'), $this->stat('20261105', ['domainReputation' => 'HIGH']), $this->stat('20261107', ['domainReputation' => 'BAD'])]);
        $this->assertSame('fail', $this->alertState(), 'order in the reply does not matter, the newest date wins');
    }

    public function test_the_worst_ip_reputation_is_stored_and_unknown_labels_are_ignored(): void
    {
        $this->pull([$this->stat('20261106', ['ipReputations' => [['reputation' => 'HIGH'], ['reputation' => 'LOW'], ['reputation' => 'MYSTERY'], ['reputation' => 'MEDIUM']]])]);
        $this->assertSame('LOW', $this->db->one('SELECT ip_reputation FROM postmaster_stats')['ip_reputation']);
        $this->pull([$this->stat('20261106', ['ipReputations' => 'nonsense'])]);
        $this->assertNull($this->db->one('SELECT ip_reputation FROM postmaster_stats')['ip_reputation']);
        $this->pull([$this->stat('20261106', ['ipReputations' => [['reputation' => 'BAD'], ['reputation' => 'HIGH']]])]);
        $this->assertSame('BAD', $this->db->one('SELECT ip_reputation FROM postmaster_stats')['ip_reputation']);
    }

    public function test_rows_with_odd_names_or_shapes_are_dropped_and_missing_numbers_store_null(): void
    {
        $note = $this->pull([
            ['name' => 'domains/example.com/trafficStats/2026110'], ['name' => 'domains/example.com/trafficStats/202611061'],
            ['name' => 'domains/example.com/trafficStats/abcdefgh'], ['name' => ''], ['nothing' => 1], 'text', null, 7,
            ['name' => 'domains/example.com/trafficStats/20261106', 'dkimSuccessRatio' => 'n/a', 'spfSuccessRatio' => '0.5', 'dmarcSuccessRatio' => 1],
        ]);
        $this->assertSame('1 days stored', $note);
        $row = $this->db->one('SELECT * FROM postmaster_stats');
        $this->assertSame('2026-11-06', $row['day']);
        $this->assertNull($row['auth_dkim']);
        $this->assertEquals(0.5, $row['auth_spf']);
        $this->assertEquals(1, $row['auth_dmarc']);
        $this->assertNull($row['spam_rate']);
        $this->assertNull($row['domain_reputation']);
    }

    public function test_an_empty_reply_stores_nothing_and_raises_no_alert(): void
    {
        $this->assertSame('0 days stored', $this->pull([]));
        $this->assertNull($this->alertState());
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM postmaster_stats')['n']);
    }

    public function test_paging_follows_the_token_but_stops_after_three_pages(): void
    {
        $page = fn (string $day, string $next) => $this->reply(200, ['trafficStats' => [$this->stat($day)], 'nextPageToken' => $next]);
        $this->answers = [$this->token(), $page('20261103', 'p2'), $page('20261104', 'p3'), $page('20261105', 'p4'), $page('20261106', 'p5')];
        $this->assertSame('3 days stored', $this->google()->run());
        $this->assertCount(4, $this->calls, 'one token call and three pages, never a fourth page');
        $this->assertStringNotContainsString('pageToken', $this->calls[1]['url']);
        $this->assertStringContainsString('pageToken=p2', $this->calls[2]['url']);
        $this->assertStringContainsString('pageToken=p3', $this->calls[3]['url']);
    }

    public function test_the_request_asks_for_a_seven_day_window_and_carries_the_bearer_token(): void
    {
        $this->pull([]);
        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertStringContainsString('grant_type=refresh_token', (string) $this->calls[0]['body']);
        $get = $this->calls[1];
        $this->assertSame('GET', $get['method']);
        $this->assertContains('Authorization: Bearer AT-123', $get['headers']);
        $this->assertStringContainsString('startDate.year=2026&startDate.month=10&startDate.day=31', $get['url']);
        $this->assertStringContainsString('/v1/domains/example.com/trafficStats?', $get['url']);
    }

    public function test_a_domain_name_cannot_break_out_of_the_request_path(): void
    {
        $this->db->query("UPDATE domains SET name = 'we ird/../x.example.com'");
        $this->pull([]);
        $this->assertStringContainsString('/v1/domains/we%20ird%2F..%2Fx.example.com/trafficStats', $this->calls[1]['url']);
    }

    public function test_forbidden_and_not_found_count_as_not_registered_other_codes_fail(): void
    {
        foreach ([403, 404] as $code) {
            $this->answers = [$this->token(), $this->reply($code, 'no')];
            $this->assertSame("0 days stored, 1 domains not registered in Postmaster Tools", $this->google()->run());
        }
        foreach ([401, 429, 500, 503] as $code) {
            $this->answers = [$this->token(), $this->reply($code, 'oops')];
            try {
                $this->google()->run();
                $this->fail("HTTP $code should throw");
            } catch (\RuntimeException $e) {
                $this->assertSame("example.com: Postmaster Tools answered HTTP $code", $e->getMessage());
            }
        }
    }

    public function test_a_200_that_is_not_json_is_a_failure_not_an_empty_week(): void
    {
        $this->answers = [$this->token(), $this->reply(200, '<html>login</html>')];
        $this->expectException(\RuntimeException::class);
        $this->google()->run();
    }

    public function test_one_failing_domain_does_not_stop_the_next_and_the_errors_are_joined(): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('second.test','b.second.test','active','2026-01-01 00:00:00')");
        $this->answers = [$this->token(), $this->reply(500, 'x'), $this->reply(200, ['trafficStats' => [['name' => 'domains/second.test/trafficStats/20261106']]])];
        try {
            $this->google()->run();
            $this->fail('expected the first domain to be reported');
        } catch (\RuntimeException $e) {
            $this->assertSame('example.com: Postmaster Tools answered HTTP 500', $e->getMessage());
        }
        $this->assertSame('second.test', $this->db->one('SELECT domain FROM postmaster_stats')['domain'], 'the second domain was still stored');
    }

    public function test_a_transport_error_surfaces_its_message_per_domain(): void
    {
        $this->answers = [$this->token(), $this->reply(0, '', 'The request failed or timed out.')];
        $this->expectExceptionMessage('example.com: The request failed or timed out.');
        $this->google()->run();
    }

    public function test_a_bad_token_reply_never_echoes_the_body_or_the_secrets(): void
    {
        foreach ([$this->reply(400, ['error' => 'invalid_grant', 'client_secret' => 'LEAK-ME', 'refresh_token' => 'rt']), $this->reply(200, 'not json'),
                  $this->reply(200, ['access_token' => 12345]), $this->reply(200, ['access_token' => null]), $this->reply(0, '', 'boom LEAK-ME')] as $bad) {
            $this->answers = [$bad];
            try {
                $this->google('LEAK-ME')->run();
                $this->fail('a refused token must throw');
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith('Google refused the refresh token (HTTP ', $e->getMessage());
                $this->assertStringNotContainsString('LEAK-ME', $e->getMessage());
                $this->assertStringNotContainsString('invalid_grant', $e->getMessage());
            }
        }
    }

    public function test_the_alert_text_gives_the_percentage_and_says_what_to_do_only_when_bad(): void
    {
        $this->pull([$this->stat('20261106', ['userReportedSpamRatio' => 0.0042])]);
        $mail = $this->emails()[0];
        $this->assertStringContainsString('Spam reports: 0.42 percent', $mail);
        $this->assertStringContainsString('Diagnose First', $mail);
        $this->pull([$this->stat('20261106')]);
        $this->assertStringContainsString('Gmail reputation for example.com', $this->emails()[1]);
        $this->assertStringNotContainsString('Diagnose First', $this->emails()[1]);
    }
}
