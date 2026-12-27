<?php // tests/Controllers/AuthControllerEdgeCasesTest.php
namespace App\Tests\Controllers;
use Kip\{App, Database};
use Kip\Http\Response;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** Login, throttle, logout and the password reset flow, driven through the HTTP layer with a real database and a mail log file. */
final class AuthControllerEdgeCasesTest extends TestCase
{
    private App $app;
    private Database $db;
    private string $mailLog;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->mailLog = sys_get_temp_dir() . '/kipsend-auth-' . bin2hex(random_bytes(4)) . '.log';
        $this->app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => $root . '/app/views', 'base_url' => 'https://send.example.test/',
            'mail' => ['transport' => 'log', 'log_path' => $this->mailLog, 'from' => 'noreply@send.example.test']]);
        $this->db = $this->app->container->make(Database::class);
        foreach (glob($root . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->db->query('INSERT INTO users (email, password_hash, is_admin) VALUES (?, ?, 1)', ['boss@example.com', password_hash('right-password', PASSWORD_DEFAULT)]);
    }

    protected function tearDown(): void
    {
        @unlink($this->mailLog);
    }

    private function fresh(): TestClient
    {
        $c = new TestClient($this->app);
        $c->get('/auth/login');
        return $c;
    }

    private function mail(): string
    {
        return is_file($this->mailLog) ? (string) file_get_contents($this->mailLog) : '';
    }

    private function tokenFromMail(): string
    {
        $this->assertSame(1, preg_match('~https://send\.example\.test/auth/reset/([0-9a-f]+)~', $this->mail(), $m), $this->mail());
        return $m[1];
    }

    private function error(Response $r): string
    {
        return preg_match('~id="form-error"[^>]*>(.*?)</p>~s', $r->body, $m) === 1 ? trim(html_entity_decode($m[1])) : '';
    }

    public function test_a_correct_login_redirects_home_and_opens_a_session(): void
    {
        $c = $this->fresh();
        $r = $c->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password']);
        $this->assertSame(302, $r->status);
        $this->assertSame('/', $r->headers['Location'] ?? null);
        $this->assertSame(1, $c->session->get('user_id'));
        $this->assertSame(200, $c->get('/dashboard')->status, 'the session reaches an admin page');
    }

    public function test_an_unknown_email_and_a_wrong_password_get_the_same_answer(): void
    {
        $c = $this->fresh();
        $wrong = $c->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'nope']);
        $unknown = $c->postWithToken('/auth/attempt', ['email' => 'ghost@example.com', 'password' => 'nope']);
        $this->assertSame(200, $wrong->status);
        $this->assertSame($this->error($wrong), $this->error($unknown));
        $this->assertSame('Wrong email or password', $this->error($wrong));
        $this->assertNull($c->session->get('user_id'));
    }

    public function test_a_password_with_a_nul_byte_is_a_plain_failure_not_a_server_error(): void
    {
        $c = $this->fresh();
        foreach (['boss@example.com', 'ghost@example.com'] as $email) {
            $r = $c->postWithToken('/auth/attempt', ['email' => $email, 'password' => "wrong-password\0x"]);
            $this->assertSame(200, $r->status, $email);
            $this->assertSame('Wrong email or password', $this->error($r));
        }
    }

    public function test_the_right_password_followed_by_a_nul_byte_and_junk_does_not_log_in(): void
    {
        $c = $this->fresh();
        $r = $c->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => "right-password\0junk"]);
        $this->assertSame('Wrong email or password', $this->error($r));
        $this->assertNull($c->session->get('user_id'));
    }

    public function test_an_empty_form_is_a_failure_and_a_login_is_not_case_folded(): void
    {
        $c = $this->fresh();
        $this->assertSame('Wrong email or password', $this->error($c->postWithToken('/auth/attempt', [])));
        $r = $c->postWithToken('/auth/attempt', ['email' => 'BOSS@example.com', 'password' => 'right-password']);
        $this->assertSame(200, $r->status, 'the stored email is matched exactly');
        $this->assertNull($c->session->get('user_id'));
    }

    public function test_a_tokenless_login_post_is_refused_on_cross_site_evidence_and_nothing_is_counted(): void
    {
        $c = $this->fresh();
        $r = $c->post('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password'], ['sec-fetch-site' => 'cross-site']);
        $this->assertSame(403, $r->status);
        $this->assertNull($c->session->get('user_id'));
        $r = $c->post('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password'], ['origin' => 'https://evil.example', 'host' => 'send.example.test']);
        $this->assertSame(403, $r->status, 'a foreign Origin is cross-site evidence too');
        $this->assertNull($c->session->get('user_id'));
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM login_failures')['n'], 'a refused form is not counted as a guess');
    }

    public function test_the_login_form_does_not_answer_a_get_on_the_post_route(): void
    {
        $r = $this->fresh()->get('/auth/attempt');
        $this->assertGreaterThanOrEqual(400, $r->status);
        $this->assertLessThan(500, $r->status);
    }

    public function test_the_login_page_names_a_provider_failure_but_ignores_unknown_flags(): void
    {
        $c = new TestClient($this->app);
        $this->assertStringContainsString('did not complete', $c->get('/auth/login', ['oauth' => 'failed'])->body);
        $this->assertStringContainsString('cannot sign you in directly', $c->get('/auth/login', ['oauth' => 'refused'])->body);
        $this->assertSame('', $this->error($c->get('/auth/login', ['oauth' => 'nonsense'])));
        $this->assertSame('', $this->error($c->get('/auth/login', ['oauth' => '<script>'])));
    }

    public function test_the_block_applies_to_the_correct_password_and_does_not_add_failures(): void
    {
        $c = $this->fresh();
        for ($i = 0; $i < 5; $i++) $c->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'bad']);
        $r = $c->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password']);
        $this->assertSame(429, $r->status);
        $this->assertSame('Too many attempts, try again in 15 minutes.', $this->error($r));
        $this->assertNull($c->session->get('user_id'));
        $this->assertSame(5, (int) $this->db->one('SELECT COUNT(*) n FROM login_failures')['n'], 'a blocked request is refused without recording another failure');
    }

    public function test_a_successful_login_clears_earlier_failures_for_the_pair(): void
    {
        $c = $this->fresh();
        for ($i = 0; $i < 3; $i++) $c->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'bad']);
        $c->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM login_failures')['n']);
    }

    public function test_logout_ends_the_session_and_needs_a_post_with_a_token(): void
    {
        $c = (new TestClient($this->app))->actingAs(1);
        $this->assertContains($c->post('/auth/logout')->status, [403, 419], 'no token, no logout');
        $this->assertSame(1, $c->session->get('user_id'));
        $r = $c->postWithToken('/auth/logout');
        $this->assertSame(302, $r->status);
        $this->assertSame('/', $r->headers['Location'] ?? null);
        $this->assertNull($c->session->get('user_id'));
        $this->assertSame(302, $c->get('/dashboard')->status, 'the dashboard asks for a login again');
    }

    public function test_a_guest_cannot_post_logout(): void
    {
        $c = $this->fresh();
        $r = $c->postWithToken('/auth/logout');
        $this->assertSame(302, $r->status);
        $this->assertStringContainsString('/auth/login', (string) ($r->headers['Location'] ?? ''));
    }

    public function test_remind_mails_a_link_built_from_base_url_for_a_known_account_only(): void
    {
        $c = $this->fresh();
        $known = $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $this->assertSame(200, $known->status);
        $this->assertStringContainsString('To: boss@example.com', $this->mail());
        $this->assertStringContainsString('valid 30 minutes', $this->mail());
        $this->assertStringNotContainsString('send.example.test//auth', $this->mail(), 'the trailing slash of base_url is not doubled');
        $token = $this->tokenFromMail();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertSame(hash('sha256', $token), $this->db->one('SELECT token_hash FROM password_resets WHERE email = ?', ['boss@example.com'])['token_hash'], 'only the hash is stored');
    }

    public function test_remind_answers_the_same_page_whether_or_not_the_account_exists(): void
    {
        $a = $this->fresh()->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        @unlink($this->mailLog);
        $b = $this->fresh()->postWithToken('/auth/remind', ['email' => 'ghost@example.com']);
        $c = $this->fresh()->postWithToken('/auth/remind', []);
        $this->assertSame($a->status, $b->status);
        $this->assertSame($a->body === $b->body, true, 'identical markup, no enumeration');
        $this->assertSame($b->body === $c->body, true);
        $this->assertSame('', $this->mail(), 'no mail for an unknown or empty address');
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) n FROM password_resets WHERE email = 'ghost@example.com'")['n']);
    }

    public function test_a_second_reminder_replaces_the_first_link(): void
    {
        $c = $this->fresh();
        $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $first = $this->tokenFromMail();
        @unlink($this->mailLog);
        $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $second = $this->tokenFromMail();
        $this->assertNotSame($first, $second);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM password_resets')['n'], 'one live token per account');
        $this->assertStringContainsString('invalid or has expired', $this->error($c->postWithToken('/auth/confirm', ['token' => $first, 'password' => 'brand-new-password'])));
    }

    public function test_reminders_are_capped_per_account(): void
    {
        $c = $this->fresh();
        for ($i = 0; $i < 12; $i++) $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $this->assertLessThan(12, substr_count($this->mail(), 'Subject: Reset your password'), 'a burst does not mail the owner every time');
        $this->assertGreaterThanOrEqual(1, substr_count($this->mail(), 'Subject: Reset your password'));
    }

    public function test_the_reset_form_echoes_a_hostile_token_escaped(): void
    {
        $r = $this->fresh()->postWithToken('/auth/confirm', ['token' => '"><script>alert(1)</script>', 'password' => 'short']);
        $this->assertSame(422, $r->status);
        $this->assertStringNotContainsString('<script>alert(1)', $r->body);
        $this->assertStringContainsString('&lt;script&gt;', $r->body);
    }

    public function test_the_reset_page_opens_for_any_token_and_never_leaks_account_state(): void
    {
        $r = (new TestClient($this->app))->get('/auth/reset/' . str_repeat('a', 64));
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('value="' . str_repeat('a', 64) . '"', $r->body);
        $this->assertStringNotContainsString('form-error', $r->body, 'the page cannot tell a bad link from a good one before submit');
    }

    public function test_confirm_enforces_the_length_rule_at_the_boundary(): void
    {
        $c = $this->fresh();
        $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $t = $this->tokenFromMail();
        $short = $c->postWithToken('/auth/confirm', ['token' => $t, 'password' => str_repeat('a', 14)]);
        $this->assertSame(422, $short->status);
        $this->assertStringContainsString('at least 15 characters', $short->body);
        $this->assertStringContainsString('minlength="15"', $short->body, 'the browser says the same before the form is sent');
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM password_resets')['n'], 'a rejected password does not burn the link');
        $this->assertSame(302, $c->postWithToken('/auth/confirm', ['token' => $t, 'password' => 'fifteen letters'])->status, 'fifteen is enough');
    }

    public function test_confirm_refuses_a_password_made_from_the_email_name_without_burning_the_link(): void
    {
        $c = $this->fresh();
        $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $t = $this->tokenFromMail();
        $r = $c->postWithToken('/auth/confirm', ['token' => $t, 'password' => 'boss-boss-111111']);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('too easy to guess', $r->body);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM password_resets')['n']);
    }

    public function test_the_password_rule_is_not_a_web_address(): void
    {
        $this->assertSame(404, $this->fresh()->get('/auth/passwordproblem/a/b')->status);
    }

    public function test_confirm_refuses_an_overlong_password_even_without_a_working_link(): void
    {
        $r = $this->fresh()->postWithToken('/auth/confirm', ['token' => 'guessed', 'password' => str_repeat('a', 20000) . 'bcde']);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('at most 1024 characters', $this->error($r));
    }

    public function test_confirm_refuses_a_nul_byte_without_burning_the_link(): void
    {
        $c = $this->fresh();
        $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $t = $this->tokenFromMail();
        $r = $c->postWithToken('/auth/confirm', ['token' => $t, 'password' => "long-enough\0tail"]);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('NUL byte', $r->body);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM password_resets')['n']);
    }

    public function test_a_valid_link_changes_the_password_once_and_revokes_old_sessions(): void
    {
        $c = $this->fresh();
        $stale = (new TestClient($this->app))->actingAs(1);
        $this->assertSame(200, $stale->get('/dashboard')->status);

        $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $t = $this->tokenFromMail();
        $r = $c->postWithToken('/auth/confirm', ['token' => $t, 'password' => 'brand-new-password']);
        $this->assertSame(302, $r->status);
        $this->assertSame('/auth/login', $r->headers['Location'] ?? null);

        $again = $c->postWithToken('/auth/confirm', ['token' => $t, 'password' => 'another-new-pass']);
        $this->assertSame(422, $again->status, 'the link works once');
        $this->assertSame(302, $stale->get('/dashboard')->status, 'a session opened before the reset is revoked');

        $login = $this->fresh();
        $this->assertSame('Wrong email or password', $this->error($login->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password'])));
        $this->assertSame(302, $login->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'brand-new-password'])->status);
    }

    public function test_an_expired_link_is_refused_and_leaves_the_password_alone(): void
    {
        $c = $this->fresh();
        $c->postWithToken('/auth/remind', ['email' => 'boss@example.com']);
        $t = $this->tokenFromMail();
        $this->db->query('UPDATE password_resets SET expires_at = ?', [date('c', time() - 1)]);
        $r = $c->postWithToken('/auth/confirm', ['token' => $t, 'password' => 'brand-new-password']);
        $this->assertSame(422, $r->status);
        $this->assertStringContainsString('invalid or has expired', $r->body);
        $this->assertSame(302, $this->fresh()->postWithToken('/auth/attempt', ['email' => 'boss@example.com', 'password' => 'right-password'])->status);
    }

    public function test_empty_and_guessed_tokens_are_refused_with_the_same_message(): void
    {
        $c = $this->fresh();
        foreach (['', 'abc', str_repeat('0', 64), str_repeat('é', 40)] as $token) {
            $r = $c->postWithToken('/auth/confirm', ['token' => $token, 'password' => 'brand-new-password']);
            $this->assertSame(422, $r->status, $token);
            $this->assertStringContainsString('invalid or has expired', $r->body);
        }
    }

    public function test_the_failed_confirm_page_keeps_the_token_so_a_retry_can_be_typed(): void
    {
        $r = $this->fresh()->postWithToken('/auth/confirm', ['token' => 'tok123', 'password' => 'short']);
        $this->assertStringContainsString('value="tok123"', $r->body);
    }
}
