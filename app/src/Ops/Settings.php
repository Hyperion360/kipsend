<?php // app/src/Ops/Settings.php
namespace App\Ops;
use Kip\Database;

/** Key/value state kept between runs (warm-up cap, throttle levels). */
final class Settings
{
    public function __construct(private Database $db) {}

    public function get(string $key): ?string
    {
        $row = $this->db->one('SELECT value FROM settings WHERE "key" = ?', [$key]);
        return $row === null ? null : (string) $row['value'];
    }

    public function set(string $key, string $value, ?int $now = null): void
    {
        $this->db->query(
            'INSERT INTO settings ("key", value, updated_at) VALUES (?,?,?)
             ON CONFLICT("key") DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            [$key, $value, gmdate('Y-m-d H:i:s', $now ?? time())]
        );
    }

    public function delete(string $key): void
    {
        $this->db->query('DELETE FROM settings WHERE "key" = ?', [$key]);
    }
}
