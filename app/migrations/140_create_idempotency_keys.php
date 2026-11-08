<?php // app/migrations/140_create_idempotency_keys.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // response IS NULL means reserved: the first request is still running.
        $db->query("CREATE TABLE idempotency_keys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            api_key_id INTEGER NOT NULL,
            idem_key TEXT NOT NULL,
            request_hash TEXT NOT NULL,
            response TEXT,
            created_at TEXT NOT NULL
        )");
        // Per API key, so one key can never replay another key's response.
        $db->query('CREATE UNIQUE INDEX idx_idempotency_key ON idempotency_keys (api_key_id, idem_key)');
        $db->query('CREATE INDEX idx_idempotency_created ON idempotency_keys (created_at)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE IF EXISTS idempotency_keys'); }
};
