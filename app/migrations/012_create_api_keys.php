<?php // app/migrations/012_create_api_keys.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Only the SHA-256 of a key is stored; the plaintext is shown once.
        // domain_id NULL means the key may send for any domain. daily_limit
        // caps messages per UTC day: new keys start low and are raised by hand.
        $db->query('CREATE TABLE api_keys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            key_prefix TEXT NOT NULL,
            key_hash TEXT NOT NULL UNIQUE,
            domain_id INTEGER REFERENCES domains(id),
            daily_limit INTEGER NOT NULL DEFAULT 200,
            last_used_at TEXT,
            revoked_at TEXT,
            created_at TEXT NOT NULL
        )');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE api_keys'); }
};
