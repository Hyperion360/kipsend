<?php // app/migrations/143_create_unsubscribe_links.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Who each unsubscribe link belongs to. The link sits in the reader's inbox far longer than the
        // message row lives (retention_days), so this keeps only what the link needs. No foreign key:
        // a domain whose messages have aged out must not be held in place by these rows.
        $db->query('CREATE TABLE unsubscribe_links (public_id TEXT PRIMARY KEY, domain_id INTEGER NOT NULL, to_email TEXT NOT NULL, created_at TEXT NOT NULL) WITHOUT ROWID');
        $db->query('CREATE INDEX idx_unsubscribe_links_created ON unsubscribe_links (created_at)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE unsubscribe_links'); }
};
