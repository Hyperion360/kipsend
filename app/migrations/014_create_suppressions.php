<?php // app/migrations/014_create_suppressions.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Addresses we refuse to send to. email is stored lowercased. A NULL
        // expires_at never expires (hard bounces, manual adds).
        $db->query('CREATE TABLE suppressions (
            email TEXT PRIMARY KEY,
            reason TEXT NOT NULL,
            source TEXT NOT NULL,
            dsn TEXT,
            detail TEXT,
            created_at TEXT NOT NULL,
            expires_at TEXT
        )');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE suppressions'); }
};
