<?php // app/src/Dashboard/Gate.php
namespace App\Dashboard;
use Kip\{Database, Session};

/** Who may use the dashboard: a logged-in user whose users.is_admin is 1. */
final class Gate
{
    private ?bool $admin = null;

    public function __construct(private Session $session, private Database $db) {}

    public function isAdmin(): bool
    {
        // One indexed lookup per request, remembered: the layout nav reuses it.
        return $this->admin ??= $this->lookup();
    }

    private function lookup(): bool
    {
        $id = $this->session->get('user_id');
        if ($id === null) return false;
        return (bool) ($this->db->one('SELECT is_admin FROM users WHERE id = ?', [$id])['is_admin'] ?? false);
    }
}
