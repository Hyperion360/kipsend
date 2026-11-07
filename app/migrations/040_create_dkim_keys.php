<?php // app/migrations/040_create_dkim_keys.php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Only the PATH of the private key is stored; the key itself lives in a
        // 0600 file so a database copy never leaks a signing key. public_key is
        // the base64 body that goes in the p= tag of the DNS record. A key is
        // 'pending' (published, not yet signing), 'active' (signing) or
        // 'retired'. At most one key per domain is active at a time.
        $db->query("CREATE TABLE dkim_keys (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            domain_id INTEGER NOT NULL REFERENCES domains(id),
            selector TEXT NOT NULL,
            private_key_path TEXT NOT NULL,
            public_key TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            created_at TEXT NOT NULL,
            activated_at TEXT
        )");
        $db->query('CREATE UNIQUE INDEX uq_dkim_keys_selector ON dkim_keys (domain_id, selector)');
    }
    public function down(Kip\Database $db): void { $db->query('DROP TABLE dkim_keys'); }
};
