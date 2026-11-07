<?php // app/migrations/131_index_messages_status_created.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The message list filtered by status walked the whole table; with created_at second the
        // newest page for one status is a short index range.
        $db->query('CREATE INDEX idx_messages_status_created ON messages (status, created_at)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP INDEX IF EXISTS idx_messages_status_created'); }
};
