<?php
use App\Mail\Dmarc\DmarcIngest;

return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Addresses compared as text put 10.0.0.1 before 9.0.0.1, so the list is ordered by this column instead.
        $db->query("ALTER TABLE dmarc_rows ADD COLUMN source_sort TEXT NOT NULL DEFAULT ''");
        foreach ($db->all('SELECT DISTINCT domain_id, source_ip FROM dmarc_rows') as $r) {
            $db->query('UPDATE dmarc_rows SET source_sort = ? WHERE domain_id = ? AND source_ip = ?',
                [DmarcIngest::sortKey($r['source_ip']), $r['domain_id'], $r['source_ip']]);
        }
        $db->query('DROP INDEX idx_dmarc_rows_source');
        $db->query('CREATE INDEX idx_dmarc_rows_source ON dmarc_rows (domain_id, source_sort, source_ip, count, dkim, spf)');
    }
    public function down(Kip\Database $db): void
    {
        $db->query('DROP INDEX idx_dmarc_rows_source');
        $db->query('ALTER TABLE dmarc_rows DROP COLUMN source_sort');
        $db->query('CREATE INDEX idx_dmarc_rows_source ON dmarc_rows (domain_id, source_ip, count, dkim, spf)');
    }
};
