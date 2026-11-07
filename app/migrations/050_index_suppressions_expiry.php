<?php // app/migrations/050_index_suppressions_expiry.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The overview counts live suppressions (expires_at IS NULL OR in the
        // future). Without this index that count reads the whole table.
        $db->query('CREATE INDEX idx_suppressions_expires ON suppressions (expires_at)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP INDEX idx_suppressions_expires'); }
};
