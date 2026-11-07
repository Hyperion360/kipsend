<?php // app/migrations/120_create_login_failures.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Failed logins keyed on address plus email (see App\Ops\LoginGuard).
        $db->query('CREATE TABLE login_failures (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ip TEXT NOT NULL,
            email TEXT NOT NULL,
            failed_at INTEGER NOT NULL
        )');
        $db->query('CREATE INDEX idx_login_failures_ip_email ON login_failures (ip, email, failed_at)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE login_failures'); }
};
