<?php // app/migrations/090_add_content_scoring.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The wording score of a message, 0 to 100 with higher better; all NULL when no scorer was active.
        // spam_categories holds category counts as JSON, never the matched phrases.
        $db->query('ALTER TABLE messages ADD COLUMN spam_score INTEGER');
        $db->query('ALTER TABLE messages ADD COLUMN spam_rating TEXT');
        $db->query('ALTER TABLE messages ADD COLUMN spam_categories TEXT');
        // Per-key policy: off (never acts), warn (report in the response), block (refuse under the minimum).
        $db->query("ALTER TABLE api_keys ADD COLUMN spam_policy TEXT NOT NULL DEFAULT 'off'");
        $db->query('ALTER TABLE api_keys ADD COLUMN spam_min_score INTEGER NOT NULL DEFAULT 40');
    }
    public function down(Kip\Database $db): void
    {
        foreach (['messages' => ['spam_score', 'spam_rating', 'spam_categories'], 'api_keys' => ['spam_policy', 'spam_min_score']] as $t => $cols) {
            foreach ($cols as $c) $db->query("ALTER TABLE $t DROP COLUMN $c");
        }
    }
};
