<?php // app/migrations/110_index_messages_created_status.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The "used today" count reads created_at and status only. With both in the index it is
        // answered from the index alone, without touching the (wide) message rows.
        $db->query('CREATE INDEX idx_messages_created_status ON messages (created_at, status)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP INDEX IF EXISTS idx_messages_created_status'); }
};
