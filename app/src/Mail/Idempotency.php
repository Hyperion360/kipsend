<?php // app/src/Mail/Idempotency.php
namespace App\Mail;
use Kip\Database;

/** Remembers the first answer to a send for 24 hours, per API key, so a client retry cannot send twice. */
final class Idempotency
{
    public const TTL_SECONDS = 86400;

    private \Closure $clock;

    /** @param ?callable(): int $clock unix time; a builtin type so the container can autowire this class with the default */
    public function __construct(private Database $db, ?callable $clock = null)
    {
        $this->clock = $clock === null ? time(...) : \Closure::fromCallable($clock);
    }

    /** @return ?string the stored response to replay, or null when the caller must send (the key is now reserved). */
    public function begin(int $apiKeyId, string $key, string $body): ?string
    {
        if (preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $key) !== 1) {
            throw new ApiError(422, 'invalid_idempotency_key', 'Idempotency-Key must be 1 to 128 characters from A-Z a-z 0-9 . _ : -');
        }
        $hash = hash('sha256', $body);
        $stamp = gmdate('Y-m-d H:i:s', ($this->clock)());
        // The row can vanish between the INSERT and the SELECT (the first request released it, or a purge ran).
        // Then this request is the first use after all, so reserve again rather than send with no reservation.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $inserted = $this->db->query(
                'INSERT OR IGNORE INTO idempotency_keys (api_key_id, idem_key, request_hash, created_at) VALUES (?,?,?,?)',
                [$apiKeyId, $key, $hash, $stamp]
            )->rowCount();
            if ($inserted === 1) return null;
            $row = $this->db->one('SELECT request_hash, response FROM idempotency_keys WHERE api_key_id = ? AND idem_key = ?', [$apiKeyId, $key]);
            if ($row !== null) break;
        }
        if ($row === null) {
            throw new ApiError(409, 'idempotency_in_progress', 'A request with that Idempotency-Key is being processed. Retry shortly.', [], ['Retry-After' => '2']);
        }
        if (!hash_equals($row['request_hash'], $hash)) {
            throw new ApiError(422, 'idempotency_key_reused', 'That Idempotency-Key was already used with a different request body.');
        }
        if ($row['response'] === null) {
            throw new ApiError(409, 'idempotency_in_progress', 'A request with that Idempotency-Key is still being processed. Retry shortly.', [], ['Retry-After' => '2']);
        }
        return $row['response'];
    }

    public function complete(int $apiKeyId, string $key, string $response): void
    {
        $this->db->query('UPDATE idempotency_keys SET response = ? WHERE api_key_id = ? AND idem_key = ?', [$response, $apiKeyId, $key]);
    }

    public function release(int $apiKeyId, string $key): void
    {
        $this->db->query('DELETE FROM idempotency_keys WHERE api_key_id = ? AND idem_key = ? AND response IS NULL', [$apiKeyId, $key]);
    }

    public function purgeExpired(): int
    {
        return $this->db->query('DELETE FROM idempotency_keys WHERE created_at < ?', [gmdate('Y-m-d H:i:s', ($this->clock)() - self::TTL_SECONDS)])->rowCount();
    }
}
