<?php // app/migrations/130_index_messages_domain_created.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Per-domain rate windows filter on domain_id and order by created_at; without this they
        // scanned the table and sorted in a temp b-tree.
        $db->query('CREATE INDEX idx_messages_domain_created ON messages (domain_id, created_at)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP INDEX IF EXISTS idx_messages_domain_created'); }
};
