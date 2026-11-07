<?php // app/migrations/011_create_domains.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // One row per sending domain. bounce_domain is the host that receives
        // bounces for it (VERP return addresses are built on it). A domain
        // starts 'pending' and sends nothing until an operator activates it.
        $db->query("CREATE TABLE domains (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            bounce_domain TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            created_at TEXT NOT NULL
        )");
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE domains'); }
};
