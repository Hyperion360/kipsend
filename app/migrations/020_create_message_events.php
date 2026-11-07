<?php // app/migrations/020_create_message_events.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // One row per delivery outcome. The unique key makes re-reading a log
        // line harmless: the same queue id, recipient, kind and log time can
        // only be stored once. queue_id is '' for events that have no queue
        // (complaints). reputation is 1 when the reply points at our sending
        // reputation (5.7.x) rather than at the recipient.
        $db->query("CREATE TABLE message_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            message_id INTEGER NOT NULL REFERENCES messages(id),
            queue_id TEXT NOT NULL DEFAULT '',
            recipient TEXT NOT NULL,
            kind TEXT NOT NULL,
            dsn TEXT,
            smtp_reply TEXT,
            relay TEXT,
            type TEXT NOT NULL DEFAULT 'none',
            reputation INTEGER NOT NULL DEFAULT 0,
            event_at TEXT NOT NULL,
            created_at TEXT NOT NULL
        )");
        $db->query('CREATE UNIQUE INDEX uq_message_events_line ON message_events (queue_id, recipient, kind, event_at)');
        $db->query('CREATE INDEX idx_message_events_message ON message_events (message_id)');
        $db->query('CREATE INDEX idx_message_events_created ON message_events (created_at)');
        $db->query('CREATE INDEX idx_message_events_recipient ON message_events (recipient, kind, id)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE message_events'); }
};
