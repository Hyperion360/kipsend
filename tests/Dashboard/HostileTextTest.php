<?php // tests/Dashboard/HostileTextTest.php
namespace App\Tests\Dashboard;

/** Text that arrives from outside (remote servers, recipients, endpoints, operators' typos) must be escaped on every screen. */
final class HostileTextTest extends DashboardTestCase
{
    private const EVIL = '<img src=x onerror=alert(1)><script>alert(2)</script>"\'';

    public function test_no_screen_prints_stored_outside_text_unescaped(): void
    {
        $e = self::EVIL;
        $id = $this->seedMessage('msg_evil', 'victim@dest.test', 'bounced', '2026-11-01 10:00:00', 1, null, $e);
        $this->db->query('UPDATE messages SET detail = ?, from_email = ? WHERE id = ?', [$e, 'a@example.com', $id]);
        $this->db->query('INSERT INTO message_events (message_id, queue_id, recipient, kind, dsn, smtp_reply, relay, type, reputation, event_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$id, 'Q1', 'victim@dest.test', 'bounced', $e, $e, $e, 'hard', 0, '2026-11-01 10:00:05', '2026-11-01 10:00:05']);
        $this->db->query("INSERT INTO suppressions (email, reason, source, dsn, detail, created_at) VALUES ('s@dest.test',?,?,?,?,'2026-11-01 00:00:00')", [$e, $e, $e, $e]);
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, daily_limit, created_at, paused_at, paused_reason) VALUES (?, 'ks_abcdef', 'h', 5, '2026-11-01 00:00:00', '2026-11-02 00:00:00', ?)", [$e, $e]);
        $this->db->query("UPDATE domains SET paused_at = '2026-11-02 00:00:00', paused_reason = ? WHERE id = 1", [$e]);
        $this->db->query("INSERT INTO alerts (\"key\", state, since, detail) VALUES ('x', 'fail', '2026-11-01 00:00:00', ?)", [$e]);
        $this->db->query("INSERT INTO dns_checks (domain_id, \"check\", status, message, expected, checked_at) VALUES (1, 'spf', 'fail', ?, ?, '2026-11-01 00:00:00')", [$e, $e]);
        $this->db->query("INSERT INTO webhooks (url, secret, events, active, since_event_id, created_at) VALUES (?, 'whsec_x', 'message.bounced', 1, 0, '2026-11-01 00:00:00')", ['https://hooks.example.net/' . $e]);
        $this->db->query("INSERT INTO webhook_events (public_id, event, payload, created_at) VALUES ('evt_1', 'message.bounced', '{}', '2026-11-01 00:00:00')");
        $this->db->query("INSERT INTO webhook_deliveries (webhook_id, event_id, attempt, status_code, response_excerpt, error, next_attempt_at, state, attempted_at, created_at) VALUES (1, 1, 1, 500, ?, ?, '2026-11-01 00:00:00', 'failed', '2026-11-01 00:00:00', '2026-11-01 00:00:00')", [$e, $e]);

        foreach (['/dashboard', '/messages', '/messages/show/msg_evil', '/suppressions', '/keys', '/domains', '/domains/show/1', '/settings', '/webhooks', '/webhooks/show/1'] as $path) {
            $body = $this->ok($this->admin->get($path));
            $this->assertStringNotContainsString('<script>alert(2)', $body, $path);
            $this->assertStringNotContainsString('<img src=x', $body, $path);
            $this->assertStringNotContainsString('onerror=alert(1)>', $body, $path);
            if (in_array($path, ['/messages/show/msg_evil', '/keys', '/webhooks/show/1', '/suppressions', '/settings'], true)) {
                $this->assertStringContainsString('&lt;img src=x', $body, "$path shows the text, escaped (so this test is not vacuous)");
            }
        }
    }
}
