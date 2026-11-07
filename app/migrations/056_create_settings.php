<?php // app/migrations/056_create_settings.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Small key/value store for state the operations layer carries between
        // runs: the warm-up cap, the throttle level of each provider group.
        $db->query('CREATE TABLE settings (
            "key" TEXT PRIMARY KEY,
            value TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE settings'); }
};
