<?php // app/src/Ops/LoginGuard.php
namespace App\Ops;
use Kip\Database;

/**
 * Login failure limits keyed on client address plus email. The framework's own
 * counter treats an email on its own as a bucket, so a stranger's wrong guesses at
 * the admin's address from anywhere would lock the admin out. Here a failure only
 * counts against the address it came from: five per address and email, and a looser
 * twenty per address across all emails. After each attempt the framework's rows for
 * that address are removed, so its email-wide bucket never fills.
 */
final class LoginGuard
{
    public const PER_PAIR = 5;
    public const PER_IP = 20;
    public const WINDOW_SECONDS = 900;

    public function __construct(private Database $db) {}

    public function blocked(string $email, string $ip, ?int $now = null): bool
    {
        $since = ($now ?? time()) - self::WINDOW_SECONDS;
        $this->db->query('DELETE FROM login_failures WHERE failed_at <= ?', [$since]);
        $row = $this->db->one(
            'SELECT COALESCE(SUM(email = ?), 0) AS pair, COUNT(*) AS ip_total FROM login_failures WHERE ip = ? AND failed_at > ?',
            [$email, $ip, $since]
        );
        return (int) $row['pair'] >= self::PER_PAIR || (int) $row['ip_total'] >= self::PER_IP;
    }

    public function failed(string $email, string $ip, ?int $now = null): void
    {
        $this->db->query('INSERT INTO login_failures (ip, email, failed_at) VALUES (?, ?, ?)', [$ip, $email, $now ?? time()]);
    }

    public function cleared(string $email, string $ip): void
    {
        $this->db->query('DELETE FROM login_failures WHERE ip = ? AND email = ?', [$ip, $email]);
    }

    /** Call after Auth::attempt(): records the outcome and drops the framework's rows for this address. */
    public function settle(string $email, string $ip, bool $succeeded): void
    {
        $this->db->query("DELETE FROM login_attempts WHERE kind = 'login' AND ip = ?", [$ip]);
        $succeeded ? $this->cleared($email, $ip) : $this->failed($email, $ip);
    }
}
