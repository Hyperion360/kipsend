<?php // app/migrations/081_index_postmaster_stats_day.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // The health screen reads the last few days of signals. The table gains
        // a row per domain per day and is never trimmed, so that read needs a range on day.
        $db->query('CREATE INDEX idx_postmaster_stats_day ON postmaster_stats (day)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP INDEX idx_postmaster_stats_day'); }
};
