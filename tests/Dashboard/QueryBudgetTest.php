<?php // tests/Dashboard/QueryBudgetTest.php
namespace App\Tests\Dashboard;
use Kip\Testing\TestClient;

/**
 * Guide chapter 15 on the dashboard pages. An #[Auth] page also runs two lookups on `users`
 * (the framework's session check, and the is_admin gate the nav reuses); those sit outside the
 * budget. Everything else must be exactly one query, with no table scan or sort on the big tables.
 */
final class QueryBudgetTest extends DashboardTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedStats(gmdate('Y-m-d'), 10, 8, 1);
        $id = $this->seedMessage('pub-1', 'ann@dest.test', 'bounced', gmdate('Y-m-d H:i:s'));
        $this->seedEvent($id, 'bounced', '550 5.1.1 unknown', 'hard');
        $this->seedEvent($id, 'deferred', '451 try later', 'soft', '2026-11-01 10:00:01');
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('s@x.test','manual','t','2026-01-01 00:00:00')");
        $this->key('k', null, 10);
    }

    /** @param array<string,string> $query */
    private function budget(string $path, array $query = [], bool $allowSort = false): void
    {
        $sql = [];
        $this->db->onQuery(function (string $q) use (&$sql): void { $sql[] = $q; });
        $res = $this->admin->get($path, $query);
        $this->db->onQuery(static fn () => null);
        $this->assertSame(200, $res->status, substr($res->body, 0, 300)); // a 404 would run zero queries and pass for the wrong reason

        $page = array_values(array_filter($sql, fn ($q) => !preg_match('/FROM users\b/', $q)));
        $this->assertCount(1, $page, "$path ran: " . implode(' | ', $page));
        $this->assertLessThanOrEqual(3, count($sql));
        $plan = implode("\n", array_column($this->db->all('EXPLAIN QUERY PLAN ' . $page[0], array_fill(0, substr_count($page[0], '?'), 1)), 'detail'));
        if (!$allowSort) $this->assertStringNotContainsString('TEMP B-TREE', $plan, $path);
        // domains and api_keys hold a handful of rows; the tables that grow must never be scanned bare.
        $this->assertDoesNotMatchRegularExpression('/^SCAN (messages|message_events|daily_stats|suppressions|dmarc_rows|dmarc_reports)$/m', $plan, $path);
    }

    public function test_overview_is_one_query(): void { $this->budget('/dashboard'); }
    public function test_message_list_is_one_query(): void { $this->budget('/messages'); }
    public function test_filtered_message_list_is_one_query(): void { $this->budget('/messages', ['status' => 'bounced', 'recipient' => 'ann@dest.test', 'from' => '2026-01-01']); }
    // A "starts with" recipient is a range on the to_email index, so the matches (only those) are sorted by date.
    public function test_prefix_recipient_search_is_one_query_and_sorts_only_its_matches(): void { $this->budget('/messages', ['recipient' => 'ann*'], true); }
    public function test_message_detail_is_one_query(): void { $this->budget('/messages/show/pub-1'); }
    public function test_suppressions_is_one_query(): void { $this->budget('/suppressions', ['q' => 's']); }
    public function test_keys_is_one_query(): void { $this->budget('/keys'); }
    public function test_domains_is_one_query(): void { $this->budget('/domains'); }
    public function test_domain_detail_is_one_query(): void { $this->budget('/domains/show/1'); }
    public function test_domain_dmarc_is_one_query(): void { $this->budget('/domains/dmarc/1'); }
    public function test_settings_is_one_query(): void
    {
        // The queue size is kept for a minute; a warm entry means the page runs its one query and nothing else.
        $this->admin->get('/settings');
        $this->budget('/settings');
    }

    public function test_settings_asks_the_mail_server_once_a_minute_not_on_every_view(): void
    {
        $this->shellCalls = [];
        $this->admin->get('/settings');
        $this->admin->get('/settings');
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertCount(1, $this->shellCalls);
        $this->assertStringContainsString('<dd>2</dd>', $body);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) AS n FROM settings WHERE \"key\" = 'queue_size'")['n']);
    }


    public function test_the_csv_export_is_one_query(): void
    {
        $sql = [];
        $this->db->onQuery(function (string $q) use (&$sql): void { $sql[] = $q; });
        $this->assertSame(200, $this->admin->get('/suppressions/export')->status);
        $this->db->onQuery(static fn () => null);
        $this->assertCount(1, array_filter($sql, fn ($q) => !preg_match('/FROM users\b/', $q)));
    }
}
