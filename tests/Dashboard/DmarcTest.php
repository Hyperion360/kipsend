<?php
namespace App\Tests\Dashboard;
use App\Mail\Dmarc\DmarcIngest;

final class DmarcTest extends DashboardTestCase
{
    private function report(string $org = 'Receiver Inc', int $domainId = 1): int
    {
        $this->db->query("INSERT INTO dmarc_reports (domain_id, org_name, report_id, begin_at, end_at, policy, received_at) VALUES (?,?,?,?,?,?,?)",
            [$domainId, $org, bin2hex(random_bytes(6)), '2026-11-05 00:00:00', '2026-11-05 23:59:59', 'none', '2026-11-06 00:00:00']);
        return (int) $this->db->lastInsertId();
    }

    private function row(int $pk, string $ip, int $count, string $dkim = 'pass', string $spf = 'pass', int $domainId = 1, string $from = 'example.com'): void
    {
        $this->db->query('INSERT INTO dmarc_rows (report_pk, domain_id, source_ip, source_sort, count, disposition, dkim, spf, header_from) VALUES (?,?,?,?,?,?,?,?,?)',
            [$pk, $domainId, $ip, DmarcIngest::sortKey($ip), $count, 'none', $dkim, $spf, $from]);
    }

    public function test_totals_are_summed_per_source_and_other_domains_are_left_out(): void
    {
        $pk = $this->report();
        $this->row($pk, '192.0.2.1', 1200, 'pass', 'fail');
        $this->row($pk, '192.0.2.1', 34, 'fail', 'pass');
        $this->row($this->report('Other', 2), '198.51.100.9', 5, 'pass', 'pass', 2);
        $body = $this->ok($this->admin->get('/domains/dmarc/1'));
        $this->assertMatchesRegularExpression('~192\.0\.2\.1\D+?>1,234<\D+?>1,200<\D+?>34<~s', $body);
        $this->assertStringNotContainsString('198.51.100.9', $body);
        $this->assertStringContainsString('not verified', $body);
        $this->assertStringContainsString('change nothing', $body);
        // The table scrolls sideways on a phone, so keyboard users must be able to focus it.
        $this->assertStringContainsString('<div class="ks-tablewrap" tabindex="0" role="region" aria-labelledby="src-c">', $body);
    }

    public function test_access_and_unknown_domain(): void
    {
        $this->assertSame(302, $this->guest->get('/domains/dmarc/1')->status);
        $this->assertSame(403, $this->member->get('/domains/dmarc/1')->status);
        $this->assertSame(404, $this->admin->get('/domains/dmarc/999')->status);
    }

    public function test_rows_without_a_domain_do_not_make_one(): void
    {
        $this->row($this->report('Gone', 999), '192.0.2.1', 1, 'pass', 'pass', 999);
        $this->assertSame(404, $this->admin->get('/domains/dmarc/999')->status);
    }

    public function test_sources_are_listed_by_address_value_not_as_text(): void
    {
        $pk = $this->report();
        foreach (['2001:db8::10', '100.0.0.1', '9.0.0.1', '2001:db8::2', '10.0.0.1'] as $ip) $this->row($pk, $ip, 1);
        $this->assertSame(['9.0.0.1', '10.0.0.1', '100.0.0.1', '2001:db8::2', '2001:db8::10'], $this->listed());
    }

    public function test_reports_stored_before_the_upgrade_are_ordered_too(): void
    {
        $migration = require dirname(__DIR__, 2) . '/app/migrations/144_order_dmarc_sources_by_address.php';
        $migration->down($this->db);
        $pk = $this->report();
        foreach (['10.0.0.1', '9.0.0.1'] as $ip) {
            $this->db->query("INSERT INTO dmarc_rows (report_pk, domain_id, source_ip, count, disposition, dkim, spf, header_from) VALUES (?,1,?,1,'none','pass','pass','example.com')", [$pk, $ip]);
        }
        $migration->up($this->db);
        $this->assertSame(['9.0.0.1', '10.0.0.1'], $this->listed());
    }

    /** @return list<string> the addresses on the first page, top to bottom */
    private function listed(): array
    {
        preg_match_all('~<th scope="row">([^<]+)</th>~', $this->ok($this->admin->get('/domains/dmarc/1')), $m);
        return $m[1];
    }

    public function test_the_201st_source_is_on_the_second_page(): void
    {
        $pk = $this->report();
        for ($i = 1; $i <= 201; $i++) $this->row($pk, "10.0.$i.1", 1);
        $first = $this->ok($this->admin->get('/domains/dmarc/1'));
        $this->assertStringContainsString('10.0.200.1', $first);
        $this->assertStringContainsString('>10.0.99.1<', $first);
        $this->assertStringNotContainsString('10.0.201.1', $first);
        $this->assertStringContainsString('after=10.0.200.1', $first);
        $second = $this->ok($this->admin->get('/domains/dmarc/1', ['after' => '10.0.200.1']));
        $this->assertStringContainsString('10.0.201.1', $second);
        $this->assertStringNotContainsString('10.0.200.1<', $second);
        $this->assertStringNotContainsString('after=', $second);
    }

    public function test_stored_strings_cannot_inject_markup(): void
    {
        $this->row($this->report('<script>a()</script>'), '<script>b()</script>', 1, 'pass', 'pass', 1, '<script>c()</script>');
        $body = $this->ok($this->admin->get('/domains/dmarc/1'));
        $this->assertStringContainsString('&lt;script&gt;b()', $body);
        $this->assertStringNotContainsString('<script>', $body);
    }

    public function test_the_empty_state_shows_the_record_to_publish(): void
    {
        $body = $this->ok($this->admin->get('/domains/dmarc/1'));
        $this->assertStringContainsString('a day or two', $body);
        $this->assertStringContainsString('_dmarc.example.com', $body);
        $this->assertStringContainsString('rua=mailto:dmarc@bounces.example.com', $body);
    }

    public function test_the_page_says_to_keep_a_parent_domains_enforcing_policy(): void
    {
        $advice = 'parent domain already enforces';
        $this->assertSame(1, substr_count($this->ok($this->admin->get('/domains/dmarc/1')), $advice), 'empty state: in the record note');
        $this->row($this->report(), '192.0.2.1', 1);
        $this->assertSame(1, substr_count($this->ok($this->admin->get('/domains/dmarc/1')), $advice), 'with reports, where no record is shown');
    }

    public function test_the_empty_state_adds_the_permission_record_for_an_outside_bounce_domain(): void
    {
        $this->db->query("UPDATE domains SET bounce_domain = 'bounces.mailer.test' WHERE id = 1");
        $this->assertStringContainsString('example.com._report._dmarc.bounces.mailer.test', $this->ok($this->admin->get('/domains/dmarc/1')));
    }

    public function test_a_page_past_the_last_source_is_not_the_first_run_message(): void
    {
        $this->row($this->report(), '192.0.2.1', 1);
        $body = $this->ok($this->admin->get('/domains/dmarc/1', ['after' => '255']));
        $this->assertStringContainsString('No more sources', $body);
        $this->assertStringNotContainsString('a day or two', $body);
    }

    public function test_the_sum_query_uses_the_covering_index(): void
    {
        $sql = [];
        $this->db->onQuery(function (string $q) use (&$sql): void { if (str_contains($q, 'dmarc_rows')) $sql[] = $q; });
        $this->ok($this->admin->get('/domains/dmarc/1'));
        $this->db->onQuery(static fn () => null);
        $plan = implode("\n", array_column($this->db->all('EXPLAIN QUERY PLAN ' . $sql[0], [1, 1, '', '']), 'detail'));
        $this->assertStringContainsString('COVERING INDEX', $plan);
        $this->assertStringNotContainsString('TEMP B-TREE', $plan);
    }

    /** The daily task runs PRAGMA optimize, and with statistics for a single domain the planner changes its mind. */
    public function test_the_sum_query_needs_no_sort_once_one_domain_has_statistics(): void
    {
        $this->db->query('DELETE FROM domains WHERE id = 2');
        $this->row($this->report(), '192.0.2.1', 1);
        $this->db->query('ANALYZE');
        $this->test_the_sum_query_uses_the_covering_index();
    }

    public function test_the_domain_page_links_here(): void
    {
        $this->assertStringContainsString('href="/domains/dmarc/1"', $this->ok($this->admin->get('/domains/show/1')));
    }

    public function test_the_empty_state_in_relay_mode_says_reports_are_not_collected(): void
    {
        $this->useServices(['provider' => 'ses']);
        $body = $this->ok($this->admin->get('/domains/dmarc/1'));
        $this->assertStringContainsString('not collected on this server', $body);
        $this->assertStringNotContainsString('rua=mailto:', $body);
        $this->assertStringNotContainsString('a day or two', $body);
    }
}
