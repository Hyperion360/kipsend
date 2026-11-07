<?php // app/migrations/060_create_webhooks.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // One row per receiving endpoint. events is a comma list of event names.
        // since_event_id is the newest outbox row when the endpoint was created:
        // older events are never sent to it, so adding an endpoint cannot backfill.
        // The secret is stored in the clear because signing needs it; it is shown once.
        $db->query('CREATE TABLE webhooks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            url TEXT NOT NULL,
            secret TEXT NOT NULL,
            events TEXT NOT NULL,
            domain_id INTEGER REFERENCES domains(id),
            active INTEGER NOT NULL DEFAULT 1,
            since_event_id INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL
        )');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE webhooks'); }
};
