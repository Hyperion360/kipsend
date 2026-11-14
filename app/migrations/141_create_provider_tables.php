<?php // app/migrations/141_create_provider_tables.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Amazon's signing certificates, so one SNS message does not cost one HTTPS fetch.
        $db->query('CREATE TABLE provider_certs (url TEXT PRIMARY KEY, pem TEXT NOT NULL, fetched_at TEXT NOT NULL)');
        // What the setup page reports: last event time, last error, subscription state.
        $db->query('CREATE TABLE provider_status (key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT NOT NULL)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE provider_status'); $db->query('DROP TABLE provider_certs'); }
};
