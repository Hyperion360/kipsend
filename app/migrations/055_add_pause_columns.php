<?php // app/migrations/055_add_pause_columns.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The circuit breaker pauses a domain or an API key without touching
        // domains.status, so 'pending' and 'active' keep their meaning. A row
        // is paused while paused_at is set; only an operator clears it.
        foreach (['domains', 'api_keys'] as $table) {
            $db->query("ALTER TABLE $table ADD COLUMN paused_at TEXT");
            $db->query("ALTER TABLE $table ADD COLUMN paused_reason TEXT");
        }
    }
    public function down(Kip\Database $db): void
    {
        foreach (['domains', 'api_keys'] as $table) {
            $db->query("ALTER TABLE $table DROP COLUMN paused_reason");
            $db->query("ALTER TABLE $table DROP COLUMN paused_at");
        }
    }
};
