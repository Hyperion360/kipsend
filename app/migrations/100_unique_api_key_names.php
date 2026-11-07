<?php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // `kipsend resume key <name>` must name exactly one key. Existing duplicates among live keys
        // get their id appended (oldest keeps the plain name), then the index keeps them apart.
        $dupes = $db->all(
            'SELECT id, name FROM api_keys WHERE revoked_at IS NULL AND id NOT IN (
                SELECT MIN(id) FROM api_keys WHERE revoked_at IS NULL GROUP BY name COLLATE NOCASE)'
        );
        foreach ($dupes as $d) {
            $db->query('UPDATE api_keys SET name = ? WHERE id = ?', [mb_substr($d['name'], 0, 90) . ' #' . $d['id'], $d['id']]);
        }
        // Partial and case-insensitive: a revoked key's name can be reused, "Site" and "site" clash.
        $db->query('CREATE UNIQUE INDEX api_keys_live_name ON api_keys (name COLLATE NOCASE) WHERE revoked_at IS NULL');
    }
    public function down(Kip\Database $db): void
    {
        $db->query('DROP INDEX IF EXISTS api_keys_live_name');
    }
};
