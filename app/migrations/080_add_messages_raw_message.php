<?php // app/migrations/080_add_messages_raw_message.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The finished message as handed to the mail server, kept only so an
        // operator can retry a failed send. NULL when it was never built, was too
        // large to keep, or has been purged (Retention clears it after a few days).
        $db->query('ALTER TABLE messages ADD COLUMN raw_message TEXT');
    }
    public function down(Kip\Database $db): void { $db->query('ALTER TABLE messages DROP COLUMN raw_message'); }
};
