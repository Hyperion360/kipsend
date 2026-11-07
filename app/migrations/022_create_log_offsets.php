<?php // app/migrations/022_create_log_offsets.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Where the log tailer stopped in each file. inode tells a rotated
        // file from a grown one.
        $db->query('CREATE TABLE log_offsets (
            path TEXT PRIMARY KEY,
            inode INTEGER NOT NULL,
            offset INTEGER NOT NULL,
            updated_at TEXT NOT NULL
        )');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE log_offsets'); }
};
