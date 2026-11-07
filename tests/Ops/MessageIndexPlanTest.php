<?php // tests/Ops/MessageIndexPlanTest.php
namespace App\Tests\Ops;

/** The hot message queries must be answered by an index, not a scan or a sort. */
final class MessageIndexPlanTest extends OpsTestCase
{
    private function plan(string $sql, array $args): string
    {
        return implode("\n", array_column($this->db->all('EXPLAIN QUERY PLAN ' . $sql, $args), 'detail'));
    }

    public function test_the_rate_window_start_walks_the_domain_created_index_without_a_sort(): void
    {
        $plan = $this->plan(
            "SELECT created_at FROM messages WHERE domain_id = ? AND status NOT IN ('suppressed', 'failed') ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET 99",
            [1]
        );
        $this->assertStringContainsString('idx_messages_domain_created', $plan);
        $this->assertStringNotContainsString('TEMP B-TREE', $plan);
    }

    public function test_the_message_list_status_filter_reads_the_status_created_index_without_a_sort(): void
    {
        $plan = $this->plan('SELECT * FROM messages WHERE status = ? ORDER BY created_at DESC, id DESC LIMIT 26 OFFSET 0', ['bounced']);
        $this->assertStringContainsString('idx_messages_status_created', $plan);
        $this->assertStringNotContainsString('TEMP B-TREE', $plan);
    }
}
