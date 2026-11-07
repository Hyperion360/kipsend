<?php // app/migrations/041_create_dns_checks.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The latest result of each check, one row per (domain, check), so a
        // screen can show every verdict in one query. domain_id NULL holds the
        // server-wide checks. SQLite treats NULLs as distinct in a plain unique
        // index, so the index folds NULL to 0 to keep one row per server check.
        $db->query('CREATE TABLE dns_checks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            domain_id INTEGER REFERENCES domains(id),
            "check" TEXT NOT NULL,
            status TEXT NOT NULL,
            message TEXT NOT NULL,
            expected TEXT,
            checked_at TEXT NOT NULL
        )');
        $db->query('CREATE UNIQUE INDEX uq_dns_checks_latest ON dns_checks (COALESCE(domain_id, 0), "check")');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE dns_checks'); }
};
