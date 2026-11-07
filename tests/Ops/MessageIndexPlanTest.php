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

    public function test_the_daily_limit_count_uses_the_partial_live_index_in_every_place_it_is_written(): void
    {
        $live = "status != 'suppressed' AND COALESCE(detail, '') != 'recipient_domain_invalid'";
        $liveAliased = "m.status != 'suppressed' AND COALESCE(m.detail, '') != 'recipient_domain_invalid'";
        foreach ([
            "SELECT COUNT(*) AS n FROM messages WHERE api_key_id = ? AND created_at >= ? AND $live",
            "SELECT COUNT(*) FROM messages m WHERE m.api_key_id = ? AND m.created_at >= ? AND $liveAliased",
        ] as $sql) {
            $this->assertStringContainsString('idx_messages_key_day_live', $this->plan($sql, [1, '2026-01-01 00:00:00']), $sql);
        }
        foreach ([\App\Dashboard\KeyList::class, \App\Dashboard\Overview::class] as $class) {
            $captured = [];
            $this->db->onQuery(function (string $q) use (&$captured): void { $captured[] = $q; });
            (new $class($this->db))->load();
            $page = array_values(array_filter($captured, fn ($q) => str_contains($q, 'recipient_domain_invalid')));
            $this->assertCount(1, $page, $class);
            $plan = $this->plan($page[0], array_fill(0, substr_count($page[0], '?'), '2026-01-01 00:00:00'));
            $this->assertStringContainsString('idx_messages_key_day_live', $plan, $class);
        }
    }
}
