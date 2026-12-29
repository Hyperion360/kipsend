<?php // tests/Dashboard/AccessTest.php
namespace App\Tests\Dashboard;
use PHPUnit\Framework\Attributes\DataProvider;

final class AccessTest extends DashboardTestCase
{
    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return ['overview' => ['/dashboard'], 'messages' => ['/messages'], 'message' => ['/messages/show/none'],
            'suppressions' => ['/suppressions'], 'export' => ['/suppressions/export'], 'keys' => ['/keys'], 'domains' => ['/domains'], 'domain' => ['/domains/show/1'], 'settings' => ['/settings']];
    }

    #[DataProvider('pages')]
    public function test_a_guest_is_sent_to_the_login_page(string $path): void
    {
        $r = $this->guest->get($path);
        $this->assertSame(302, $r->status);
        $this->assertSame('/auth/login', $r->headers['Location']);
    }

    #[DataProvider('pages')]
    public function test_a_logged_in_non_admin_gets_403(string $path): void
    {
        $r = $this->member->get($path);
        $this->assertSame(403, $r->status);
        $this->assertStringNotContainsString('<th', $r->body);
        $this->assertStringNotContainsString('href="/dashboard"', $r->body, 'no dashboard nav for a non-admin');
    }

    public function test_every_write_is_closed_to_a_non_admin_and_a_guest(): void
    {
        $key = $this->key('keep');
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('keep@x.test','manual','test','2026-11-01 00:00:00')");
        $writes = [['/suppressions/add', ['email' => 'a@x.test']], ['/suppressions/remove', ['email' => 'keep@x.test']],
            ['/keys/create', ['name' => 'n', 'daily_limit' => '5']], ['/keys/revoke/1', []], ['/keys/limit/1', ['daily_limit' => '9']], ['/keys/spam/1', ['spam_policy' => 'block', 'spam_min_score' => '90']],
            ['/domains/add', ['name' => 'evil.test']], ['/domains/activate/2', []], ['/domains/deactivate/1', []],
            ['/domains/check/1', []], ['/domains/generatekey/1', []], ['/domains/activatekey/1', []],
            ['/settings/resume', ['kind' => 'domain', 'id' => '1']], ['/settings/checks', []], ['/messages/retry/pub-x', []]];
        foreach ($writes as [$path, $data]) {
            $this->assertSame(403, $this->member->postWithToken($path, $data)->status, $path);
            $this->assertSame(302, $this->guest->post($path, $data)->status, $path);
        }
        $this->assertNull($this->db->one('SELECT revoked_at FROM api_keys WHERE id = 1')['revoked_at']);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) AS n FROM suppressions')['n']);
        $this->assertSame(2, (int) $this->db->one('SELECT COUNT(*) AS n FROM domains')['n']);
        $this->assertNotSame('', $key);
    }

    public function test_a_post_without_the_csrf_token_is_refused(): void
    {
        foreach (['/domains/add', '/domains/check/1', '/domains/generatekey/1', '/domains/activatekey/1', '/settings/resume', '/settings/checks', '/messages/retry/pub-x', '/keys/spam/1'] as $path) {
            $this->assertSame(403, $this->admin->post($path, ['name' => 'nope.test'])->status, $path);
        }
    }

    public function test_every_page_renders_for_an_admin_with_the_six_item_nav(): void
    {
        foreach (['/dashboard', '/messages', '/suppressions', '/keys', '/domains', '/domains/show/1', '/settings'] as $path) {
            $body = $this->ok($this->admin->get($path));
            foreach (['/dashboard', '/messages', '/suppressions', '/keys', '/domains', '/settings'] as $link) {
                $this->assertStringContainsString('href="' . $link . '"', $body, "$path nav has $link");
            }
            $this->assertStringContainsString('aria-current="page"', $body);
            $this->assertStringNotContainsString('<script type="text/javascript"', $body);
        }
    }

    public function test_empty_states_are_plain_english(): void
    {
        $this->assertStringContainsString('No messages yet. Send one with the API.', $this->ok($this->admin->get('/messages')));
        $this->assertStringContainsString('No suppressions yet', $this->ok($this->admin->get('/suppressions')));
        $this->assertStringContainsString('No API keys yet', $this->ok($this->admin->get('/keys')));
        $this->assertStringContainsString('No mail in the last 30 days', $this->ok($this->admin->get('/dashboard')));
    }

    public function test_webhook_and_import_writes_are_closed_to_everyone_but_an_admin_with_a_token(): void
    {
        $this->db->query("INSERT INTO webhooks (url, secret, events, active, since_event_id, created_at) VALUES ('https://hooks.example.net/x','whsec_x','message.bounced',1,0,'2026-11-01 00:00:00')");
        $writes = [['/webhooks/create', ['url' => 'https://hooks.example.net/y', 'events' => ['message.bounced']]], ['/webhooks/enable/1', []], ['/webhooks/disable/1', []],
            ['/webhooks/delete/1', []], ['/webhooks/test/1', []], ['/webhooks/redeliver/1', []], ['/suppressions/import', ['csv' => "a@x.test,manual\n"]]];
        foreach ($writes as [$path, $data]) {
            $this->assertSame(403, $this->member->postWithToken($path, $data)->status, "$path as a member");
            $this->assertSame(302, $this->guest->post($path, $data)->status, "$path as a guest");
            $this->assertSame(403, $this->admin->post($path, $data)->status, "$path without a token");
        }
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) AS n FROM webhooks WHERE active = 1')['n'], 'nothing changed');
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM suppressions')['n']);
    }

    public function test_the_webhook_screens_are_admin_only(): void
    {
        $this->db->query("INSERT INTO webhooks (url, secret, events, active, since_event_id, created_at) VALUES ('https://hooks.example.net/x','whsec_x','message.bounced',1,0,'2026-11-01 00:00:00')");
        foreach (['/webhooks', '/webhooks/show/1'] as $path) {
            $this->assertSame(302, $this->guest->get($path)->status, $path);
            $this->assertSame(403, $this->member->get($path)->status, $path);
            $body = $this->ok($this->admin->get($path));
            $this->assertStringNotContainsString('whsec_x', $body, 'the signing secret is never shown again');
        }
    }

    public function test_every_page_has_a_skip_link_to_the_main_landmark(): void
    {
        foreach (['/dashboard', '/messages', '/keys', '/domains', '/webhooks', '/settings'] as $path) {
            $body = $this->ok($this->admin->get($path));
            $this->assertMatchesRegularExpression('/<body>\s*<a class="ks-skip" href="#main">/', $body, $path);
            $this->assertStringContainsString('<main id="main"', $body, $path);
        }
        $this->assertStringContainsString('.ks-skip:focus', (string) file_get_contents(dirname(__DIR__, 2) . '/public/style.css'));
    }

    public function test_the_one_time_secret_warning_is_not_greyed_out(): void
    {
        // Grey text on the tinted secret box is under the 4.5:1 contrast minimum in both themes.
        $this->assertStringContainsString('.ks-secret p.muted { color: inherit; }', (string) file_get_contents(dirname(__DIR__, 2) . '/public/style.css'));
    }

    public function test_the_stylesheet_keeps_text_readable_and_rows_lined_up(): void
    {
        // Each of these was seen wrong in a browser. Nothing else reads the stylesheet.
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/style.css');
        $this->assertMatchesRegularExpression('~\[role=alert\]\s*\{\s*color: var\(--ks-danger\);~', $css, 'error text follows the theme');
        foreach ([
            '::placeholder { color: var(--muted); opacity: 1; }',
            '.ks-panel form.ks-inline + p { margin-top: .75rem; }',
            '.ks-tablewrap td > form:first-child, .ks-tablewrap td > details:first-child { margin-top: -.625rem; }',
            '.ks-details .ks-tablewrap tbody th { white-space: nowrap; }',
            'main.wide input[type=date] { height: 2.75rem; }',
            '.ks-tablewrap time { white-space: nowrap; }',
            // A phone: room for an address on one line, and the key forms on one line so rows stay short.
            '.ks-wrap--address { min-width: clamp(10rem, 100vw - 12rem, 13rem); }',
            '.ks-keys .ks-inline { flex-wrap: nowrap; }',
            'textarea:focus-visible, summary:focus-visible { outline: 2px solid var(--ks-accent);',
        ] as $rule) {
            $this->assertStringContainsString($rule, $css);
        }
    }

    /** In a narrow column a browser breaks "2026-11-01 00:00:00" at its hyphens; the stylesheet holds a <time> together. */
    public function test_every_date_in_a_table_is_marked_as_a_time(): void
    {
        $at = '2026-11-01 00:00:00';
        $this->seedMessage('pub-a', 'a@dest.test');
        $this->key('app');
        $this->db->query('UPDATE api_keys SET last_used_at = ?, revoked_at = ?', [$at, $at]);
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at, expires_at) VALUES ('s@x.test','manual','test',?,?)", [$at, $at]);
        $this->db->query("INSERT INTO dns_checks (domain_id, \"check\", status, message, expected, checked_at) VALUES (1,'spf','pass','ok','',?)", [$at]);
        $this->db->query("INSERT INTO webhooks (url, secret, events, active, since_event_id, created_at) VALUES ('https://hooks.example.net/x','whsec_x','message.bounced',1,0,?)", [$at]);
        $this->db->query("INSERT INTO webhook_events (public_id, event, payload, created_at) VALUES ('evt_a','message.bounced','{}',?)", [$at]);
        $this->db->query("INSERT INTO postmaster_stats (source, domain, day, raw, fetched_at) VALUES ('google','example.com',?,'{}',?)", [gmdate('Y-m-d'), $at]);
        foreach (['failed', 'pending'] as $state) {
            $this->db->query('INSERT INTO webhook_deliveries (webhook_id, event_id, next_attempt_at, state, attempted_at, created_at) VALUES (1,1,?,?,?,?)',
                [$at, $state, $state === 'failed' ? $at : null, $at]);
        }
        foreach (['/messages', '/suppressions', '/keys', '/domains', '/domains/show/1', '/webhooks', '/webhooks/show/1', '/settings'] as $path) {
            preg_match_all('~<table.*?</table>~s', $this->ok($this->admin->get($path)), $found);
            $tables = implode('', $found[0]);
            $this->assertStringContainsString('<time', $tables, $path);
            $this->assertDoesNotMatchRegularExpression('~\d{4}-\d\d-\d\d~', preg_replace('~<time[^>]*>[^<]*</time>~', '', $tables), $path);
        }
    }

    /** @return array<string, array{string,string}> */
    public static function unknownIds(): array
    {
        return ['domain' => ['/domains/show/9999', 'domain'], 'message' => ['/messages/show/none', 'message'], 'webhook' => ['/webhooks/show/9999', 'webhook']];
    }

    #[DataProvider('unknownIds')]
    public function test_an_unknown_id_gets_a_404_page_that_names_what_is_missing(string $path, string $what): void
    {
        $r = $this->admin->get($path);
        $this->assertSame(404, $r->status);
        $this->assertStringContainsString('<title>' . ucfirst($what) . ' Not Found</title>', $r->body);
        $this->assertStringContainsString("There is no $what with that ID.", $r->body);
        $this->assertStringContainsString("<a href=\"/{$what}s\" aria-current=\"page\">", $r->body);
        $this->assertStringContainsString("<a class=\"ks-standalone\" href=\"/{$what}s\">Back to the list</a>", $r->body);
    }

    /** `?q[]=x` hands PHP an array where text is expected; the pages treat it as empty. */
    public function test_a_list_where_text_is_expected_raises_no_warning(): void
    {
        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings): bool { $warnings[] = $message; return true; });
        try {
            $list = ['x'];
            $this->ok($this->admin->get('/messages', ['status' => $list, 'recipient' => $list, 'domain' => $list, 'from' => $list, 'until' => $list, 'page' => $list]));
            $this->ok($this->admin->get('/suppressions', ['q' => $list, 'page' => $list]));
            $this->ok($this->admin->get('/domains', ['after' => $list]));
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
    }
}
