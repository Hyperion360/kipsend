<?php // app/src/Mail/ApiKeys.php
namespace App\Mail;
use Kip\Database;

/** API keys. The database holds only a SHA-256 of each key. */
final class ApiKeys
{
    public const DEFAULT_DAILY_LIMIT = 200;
    public const DEFAULT_MIN_SCORE = 40;
    /** What a key can do about wording that scores badly: value => label. */
    public const POLICIES = ['off' => 'Off', 'warn' => 'Warn', 'block' => 'Block'];

    public function __construct(private Database $db) {}

    /**
     * Creates a key and returns the plaintext, which is never stored.
     *
     * @throws \InvalidArgumentException when a live key already has that name (case aside)
     */
    public function create(string $name, ?int $domainId = null, int $dailyLimit = self::DEFAULT_DAILY_LIMIT, string $spamPolicy = 'off', int $spamMinScore = self::DEFAULT_MIN_SCORE): string
    {
        $name = trim($name);
        if ($name === '') throw new \InvalidArgumentException('Give the key a name.');
        // The unique index is the real guard; this check only gives a readable message.
        if ($this->db->one('SELECT id FROM api_keys WHERE name = ? COLLATE NOCASE AND revoked_at IS NULL', [$name]) !== null) {
            throw new \InvalidArgumentException("A key named '$name' already exists. Pick another name, or revoke the old key first.");
        }
        $plain = 'ks_' . bin2hex(random_bytes(20));
        try {
            $this->db->query(
                'INSERT INTO api_keys (name, key_prefix, key_hash, domain_id, daily_limit, created_at, spam_policy, spam_min_score) VALUES (?,?,?,?,?,?,?,?)',
                [$name, substr($plain, 0, 9), hash('sha256', $plain), $domainId, $dailyLimit, gmdate('Y-m-d H:i:s'), $spamPolicy, $spamMinScore]
            );
        } catch (\PDOException $e) {
            // Two creates raced past the check above; the index refused the second.
            if (str_contains($e->getMessage(), 'UNIQUE')) throw new \InvalidArgumentException("A key named '$name' already exists. Pick another name, or revoke the old key first.");
            throw $e;
        }
        return $plain;
    }

    /** The active key row for an Authorization header value, or null. */
    public function authenticate(?string $header): ?array
    {
        if ($header === null || !preg_match('/^Bearer\s+(ks_[0-9a-f]{40})$/i', trim($header), $m)) return null;
        $row = $this->db->one('SELECT * FROM api_keys WHERE key_hash = ? AND revoked_at IS NULL', [hash('sha256', $m[1])]);
        // The stamp is for humans ("last used"), so a minute of lag is fine and saves a write per request.
        if ($row !== null && ($row['last_used_at'] === null || $row['last_used_at'] < gmdate('Y-m-d H:i:s', time() - 60))) {
            $this->db->query('UPDATE api_keys SET last_used_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), $row['id']]);
        }
        return $row;
    }

    /** False when there was no live key to revoke. */
    public function revoke(int $id): bool
    {
        return $this->db->query('UPDATE api_keys SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [gmdate('Y-m-d H:i:s'), $id])->rowCount() > 0;
    }
}
