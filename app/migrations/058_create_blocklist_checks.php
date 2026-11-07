<?php // app/migrations/058_create_blocklist_checks.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The latest answer from each blocklist. error is set when the last
        // attempt could not get an answer (timeout, refused); listed then keeps
        // its earlier value, because "no answer" never means "listed".
        // first_seen_listed marks the start of the current listing.
        $db->query('CREATE TABLE blocklist_checks (
            zone TEXT PRIMARY KEY,
            listed INTEGER NOT NULL DEFAULT 0,
            return_code TEXT,
            reason TEXT,
            error TEXT,
            checked_at TEXT NOT NULL,
            first_seen_listed TEXT
        )');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE blocklist_checks'); }
};
