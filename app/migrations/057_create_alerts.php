<?php // app/migrations/057_create_alerts.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // One row per thing we watch. state is ok, warn or fail; since is when
        // it entered that state. last_notified_at lets us tell people once per
        // change and remind them once a day, instead of on every run.
        $db->query("CREATE TABLE alerts (
            \"key\" TEXT PRIMARY KEY,
            state TEXT NOT NULL,
            since TEXT NOT NULL,
            last_notified_at TEXT,
            detail TEXT NOT NULL DEFAULT ''
        )");
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE alerts'); }
};
