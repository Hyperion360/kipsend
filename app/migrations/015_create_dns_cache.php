<?php // app/migrations/015_create_dns_cache.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Verdicts on recipient domains ('valid' or 'invalid'), so a busy sender
        // does not repeat the same DNS lookups for every message.
        $db->query("CREATE TABLE dns_cache (
            name TEXT PRIMARY KEY,
            result TEXT NOT NULL,
            checked_at TEXT NOT NULL
        )");
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE dns_cache'); }
};
