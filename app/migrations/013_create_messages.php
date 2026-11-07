<?php // app/migrations/013_create_messages.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // One row per recipient. public_id is the id API callers see and the
        // token inside the VERP return address, so a late bounce maps back to
        // its message by address alone.
        $db->query("CREATE TABLE messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            domain_id INTEGER NOT NULL REFERENCES domains(id),
            api_key_id INTEGER REFERENCES api_keys(id),
            message_id TEXT NOT NULL,
            from_email TEXT NOT NULL,
            to_email TEXT NOT NULL,
            subject TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'queued',
            detail TEXT,
            size INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        $db->query('CREATE INDEX idx_messages_key_day ON messages (api_key_id, created_at)');
        $db->query('CREATE INDEX idx_messages_to ON messages (to_email, created_at)');
        $db->query('CREATE INDEX idx_messages_created ON messages (created_at)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE messages'); }
};
