<?php // app/migrations/070_create_postmaster_stats.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // One row per source, subject and day. source is "google" (subject is a
        // domain) or "snds" (subject is a sending IP, kept in the domain column).
        // Rates are fractions (0.001 is 0.1 percent). domain_reputation holds
        // Google's reputation word, or SNDS's filter result (GREEN, YELLOW, RED).
        // raw keeps the provider's own answer for the day, so nothing is lost.
        $db->query('CREATE TABLE postmaster_stats (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source TEXT NOT NULL,
            domain TEXT NOT NULL,
            day TEXT NOT NULL,
            spam_rate REAL,
            domain_reputation TEXT,
            ip_reputation TEXT,
            auth_dkim REAL,
            auth_spf REAL,
            auth_dmarc REAL,
            raw TEXT NOT NULL,
            fetched_at TEXT NOT NULL,
            UNIQUE (source, domain, day)
        )');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE postmaster_stats'); }
};
