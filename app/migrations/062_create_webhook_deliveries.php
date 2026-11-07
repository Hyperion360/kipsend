<?php // app/migrations/062_create_webhook_deliveries.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // One row per attempt. state: pending (waiting to be sent), delivered (2xx),
        // failed (this attempt failed and the next one is already queued as a new
        // pending row), dead (the last attempt failed, nothing more is queued),
        // cancelled (the endpoint was switched off while this waited).
        $db->query("CREATE TABLE webhook_deliveries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            webhook_id INTEGER NOT NULL REFERENCES webhooks(id),
            event_id INTEGER NOT NULL REFERENCES webhook_events(id),
            attempt INTEGER NOT NULL DEFAULT 1,
            status_code INTEGER,
            response_excerpt TEXT,
            error TEXT,
            duration_ms INTEGER,
            next_attempt_at TEXT NOT NULL,
            state TEXT NOT NULL DEFAULT 'pending',
            attempted_at TEXT,
            created_at TEXT NOT NULL
        )");
        $db->query("CREATE INDEX idx_webhook_deliveries_due ON webhook_deliveries (next_attempt_at) WHERE state = 'pending'");
        $db->query('CREATE INDEX idx_webhook_deliveries_webhook ON webhook_deliveries (webhook_id, id)');
        $db->query('CREATE INDEX idx_webhook_deliveries_event ON webhook_deliveries (event_id)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE webhook_deliveries'); }
};
