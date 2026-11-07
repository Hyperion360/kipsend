<?php // app/migrations/132_index_messages_key_day_live.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The daily-limit count only sees rows that used up quota. The WHERE terms below must match
        // the query text in SendService, KeyList and Overview exactly, or the planner will not use it.
        $db->query("CREATE INDEX idx_messages_key_day_live ON messages (api_key_id, created_at) WHERE status != 'suppressed' AND COALESCE(detail, '') != 'recipient_domain_invalid'");
    }
    public function down(Kip\Database $db): void { $db->query('DROP INDEX IF EXISTS idx_messages_key_day_live'); }
};
