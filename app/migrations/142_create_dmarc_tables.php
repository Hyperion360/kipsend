<?php // app/migrations/142_create_dmarc_tables.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // DMARC aggregate reports (RFC 7489) received by mail, one row per report.
        $db->query('CREATE TABLE dmarc_reports (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            domain_id INTEGER NOT NULL,
            org_name TEXT NOT NULL,
            report_id TEXT NOT NULL,
            begin_at TEXT NOT NULL,
            end_at TEXT NOT NULL,
            policy TEXT NOT NULL,
            received_at TEXT NOT NULL
        )');
        $db->query('CREATE UNIQUE INDEX idx_dmarc_report ON dmarc_reports (domain_id, org_name, report_id)');
        // One row per record element: a source address and how its mail fared.
        $db->query('CREATE TABLE dmarc_rows (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            report_pk INTEGER NOT NULL,
            domain_id INTEGER NOT NULL,
            source_ip TEXT NOT NULL,
            count INTEGER NOT NULL,
            disposition TEXT NOT NULL,
            dkim TEXT NOT NULL,
            spf TEXT NOT NULL,
            header_from TEXT NOT NULL
        )');
        $db->query('CREATE INDEX idx_dmarc_rows_source ON dmarc_rows (domain_id, source_ip, count, dkim, spf)');
        $db->query('CREATE INDEX idx_dmarc_rows_report ON dmarc_rows (report_pk)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE IF EXISTS dmarc_rows'); $db->query('DROP TABLE IF EXISTS dmarc_reports'); }
};
