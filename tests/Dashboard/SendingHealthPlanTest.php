<?php // tests/Dashboard/SendingHealthPlanTest.php
namespace App\Tests\Dashboard;
use App\Dashboard\SendingHealth;

final class SendingHealthPlanTest extends DashboardTestCase
{
    public function test_the_used_today_count_is_answered_from_a_covering_index_not_a_table_scan(): void
    {
        $sql = [];
        $this->db->onQuery(function (string $q) use (&$sql): void { $sql[] = $q; });
        (new SendingHealth($this->db))->load(50);
        $load = array_values(array_filter($sql, fn ($q) => str_contains($q, "'used'")));
        $this->assertCount(1, $load);

        $plan = $this->db->all('EXPLAIN QUERY PLAN ' . $load[0], [gmdate('Y-m-d'), gmdate('Y-m-d 00:00:00')]);
        $details = array_column($plan, 'detail');
        $messages = array_values(array_filter($details, fn ($d) => str_contains($d, 'messages')));
        $this->assertCount(1, $messages, implode(' | ', $details));
        $this->assertStringContainsString('USING COVERING INDEX idx_messages_created_status', $messages[0]);
        $this->assertStringContainsString('created_at>?', $messages[0], 'a range search on the index, not a full scan');
    }
}
