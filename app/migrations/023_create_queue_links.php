<?php // app/migrations/023_create_queue_links.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Postfix queue id to our message. Delivery lines only carry the queue
        // id, so the link learned from the qmgr or cleanup line must outlive
        // one batch of the tailer.
        $db->query('CREATE TABLE queue_links (
            queue_id TEXT PRIMARY KEY,
            message_id INTEGER NOT NULL REFERENCES messages(id),
            created_at TEXT NOT NULL
        )');
        $db->query('CREATE INDEX idx_queue_links_message ON queue_links (message_id)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE queue_links'); }
};
