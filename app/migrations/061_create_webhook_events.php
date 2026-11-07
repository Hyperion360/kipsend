<?php // app/migrations/061_create_webhook_events.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The outbox. A row is written inside the same transaction as the state
        // change it describes, so an event exists if and only if the change
        // committed. payload is the exact JSON body that gets signed and sent.
        // fanned_out_at is NULL until the worker has made deliveries for it.
        $db->query('CREATE TABLE webhook_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            public_id TEXT NOT NULL UNIQUE,
            event TEXT NOT NULL,
            domain_id INTEGER,
            message_public_id TEXT,
            payload TEXT NOT NULL,
            fanned_out_at TEXT,
            created_at TEXT NOT NULL
        )');
        $db->query('CREATE INDEX idx_webhook_events_unsent ON webhook_events (id) WHERE fanned_out_at IS NULL');
        $db->query('CREATE INDEX idx_webhook_events_created ON webhook_events (created_at)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE webhook_events'); }
};
