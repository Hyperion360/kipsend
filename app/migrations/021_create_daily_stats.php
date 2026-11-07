<?php // app/migrations/021_create_daily_stats.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Pre-aggregated counters so a dashboard is one query. sent counts
        // messages Postfix accepted into its queue, delivered/bounced/deferred
        // count outcome events, complaints counts abuse reports. day is UTC.
        $db->query('CREATE TABLE daily_stats (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            day TEXT NOT NULL,
            domain_id INTEGER NOT NULL REFERENCES domains(id),
            sent INTEGER NOT NULL DEFAULT 0,
            delivered INTEGER NOT NULL DEFAULT 0,
            bounced INTEGER NOT NULL DEFAULT 0,
            deferred INTEGER NOT NULL DEFAULT 0,
            complaints INTEGER NOT NULL DEFAULT 0
        )');
        $db->query('CREATE UNIQUE INDEX uq_daily_stats_day_domain ON daily_stats (day, domain_id)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE daily_stats'); }
};
