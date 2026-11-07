<?php // app/src/Mail/Suppressions.php
namespace App\Mail;
use Kip\Database;

/** The do-not-send list. Addresses are compared lowercased. */
final class Suppressions
{
    public function __construct(private Database $db) {}

    /**
     * Which of these addresses are currently suppressed, as a lowercase-email => reason map.
     * One query for the whole batch.
     *
     * @param list<string> $emails
     * @return array<string, string>
     */
    public function among(array $emails): array
    {
        if ($emails === []) return [];
        $emails = array_values(array_unique(array_map('strtolower', $emails)));
        $in = implode(',', array_fill(0, count($emails), '?'));
        $rows = $this->db->all(
            "SELECT email, reason FROM suppressions WHERE email IN ($in) AND (expires_at IS NULL OR expires_at > ?)",
            [...$emails, gmdate('Y-m-d H:i:s')]
        );
        $out = [];
        foreach ($rows as $r) $out[$r['email']] = $r['reason'];
        return $out;
    }

    public function add(string $email, string $reason, string $source, ?string $dsn = null, ?string $detail = null, ?string $expiresAt = null): void
    {
        $this->db->query(
            'INSERT INTO suppressions (email, reason, source, dsn, detail, created_at, expires_at) VALUES (?,?,?,?,?,?,?)
             ON CONFLICT(email) DO UPDATE SET reason = excluded.reason, source = excluded.source, dsn = excluded.dsn,
             detail = excluded.detail, expires_at = excluded.expires_at',
            [strtolower($email), $reason, $source, $dsn, $detail, gmdate('Y-m-d H:i:s'), $expiresAt]
        );
    }

    public function remove(string $email): void
    {
        $this->db->query('DELETE FROM suppressions WHERE email = ?', [strtolower($email)]);
    }
}
