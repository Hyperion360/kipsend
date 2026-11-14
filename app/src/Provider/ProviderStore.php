<?php // app/src/Provider/ProviderStore.php
namespace App\Provider;
use Kip\Database;

/** Small key/value memory for the setup page. Keys are fixed strings chosen by the callers. */
final class ProviderStore
{
    public function __construct(private Database $db) {}

    public function record(string $key, string $value): void
    {
        $this->db->query(
            'INSERT INTO provider_status (key, value, updated_at) VALUES (?,?,?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            [$key, substr($value, 0, 500), gmdate('Y-m-d H:i:s')]
        );
    }

    /** @return array<string,array{value:string,updated_at:string}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT key, value, updated_at FROM provider_status') as $r) $out[$r['key']] = ['value' => $r['value'], 'updated_at' => $r['updated_at']];
        return $out;
    }
}
