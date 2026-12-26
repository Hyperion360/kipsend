<?php // tests/Controllers/OauthControllerEdgeCasesTest.php
namespace App\Tests\Controllers;
use App\Tests\Support\LoopbackServer;
use Kip\Auth\OAuthProvider;
use Kip\{App, Database};
use Kip\Http\Response;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** Sign in with a provider, against a stand-in provider on 127.0.0.1 only. */
final class OauthControllerEdgeCasesTest extends TestCase
{
    private static LoopbackServer $idp;
    private App $app;
    private Database $db;

    public static function setUpBeforeClass(): void
    {
        self::$idp = new LoopbackServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$idp->stop();
    }

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        self::$idp->with([]);
        $stub = ['client_id' => 'cid', 'client_secret' => 'sec', 'authorize_url' => self::$idp->url('/authorize'),
            'token_url' => self::$idp->url('/token'), 'user_url' => self::$idp->url('/user'), 'scope' => 'openid email'];
        $this->app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => $root . '/app/views', 'base_url' => 'http://localhost:8080',
            'mail' => ['transport' => 'log', 'log_path' => sys_get_temp_dir() . '/kipsend-oauth-mail.log'],
            'oauth' => ['probe' => false, 'providers' => [
                'stub' => $stub,
                'other' => ['client_id' => 'cid2', 'client_secret' => 'sec2'] + $stub,
                'nosecret' => array_diff_key($stub, ['client_secret' => 1]),
            ]]]);
        $this->db = $this->app->container->make(Database::class);
        foreach (glob($root . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->db->query('INSERT INTO users (email, password_hash, is_admin) VALUES (?, ?, 1)', ['boss@example.com', password_hash('right-password', PASSWORD_DEFAULT)]);
    }

    /** @return array{0:string,1:array<string,string>} state and the authorize query */
    private function begin(TestClient $c, string $provider = 'stub'): array
    {
        $r = $c->get("/oauth/start/$provider");
        $this->assertSame(302, $r->status);
        $url = parse_url((string) $r->headers['Location']);
        parse_str($url['query'], $q);
        return [$q['state'], $q];
    }

    private function loc(Response $r): string
    {
        return (string) ($r->headers['Location'] ?? '');
    }

    private function assertHardened(Response $r): void
    {
        $this->assertSame('no-referrer', $r->headers['Referrer-Policy'] ?? null);
        $this->assertSame('no-store', $r->headers['Cache-Control'] ?? null);
    }

    public function test_lists_where_text_is_expected_raise_no_warning_and_the_helper_route_answers_json(): void
    {
        $c = new TestClient($this->app);
        $this->begin($c);
        $warnings = [];
        set_error_handler(function (int $level, string $message) use (&$warnings): bool { $warnings[] = $message; return true; });
        try {
            $this->assertStringContainsString('oauth=failed', $this->loc($c->get('/oauth/callback/stub', ['state' => ['x'], 'code' => ['x']])));
            $this->assertSame(200, $c->get('/auth/login', ['oauth' => ['x']])->status);
            $r = $c->get('/oauth/enabled');
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $warnings);
        $this->assertSame(200, $r->status);
        $this->assertSame(['stub', 'other'], json_decode($r->body, true));
    }

    public function test_an_unconfigured_or_half_configured_provider_is_a_404_on_both_routes(): void
    {
        $c = new TestClient($this->app);
        foreach (['ghost', 'nosecret'] as $name) {
            $this->assertSame(404, $c->get("/oauth/start/$name")->status, $name);
            $this->assertSame(404, $c->get("/oauth/callback/$name", ['state' => 'x', 'code' => 'y'])->status, $name);
        }
    }

    public function test_start_sends_the_visitor_away_with_a_single_use_state_and_pkce(): void
    {
        $c = new TestClient($this->app);
        $r = $c->get('/oauth/start/stub');
        $this->assertSame(302, $r->status);
        $this->assertHardened($r);
        $this->assertStringStartsWith(self::$idp->url('/authorize?'), $this->loc($r));
        parse_str((string) parse_url($this->loc($r), PHP_URL_QUERY), $q);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('cid', $q['client_id']);
        $this->assertSame('http://localhost:8080/oauth/callback/stub', $q['redirect_uri'], 'pinned from base_url, not from the request');
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $q['state']);
    }

    public function test_the_login_page_offers_only_the_configured_providers(): void
    {
        $body = (new TestClient($this->app))->get('/auth/login')->body;
        $this->assertStringContainsString('/oauth/start/stub', $body);
        $this->assertStringContainsString('/oauth/start/other', $body);
        $this->assertStringNotContainsString('/oauth/start/nosecret', $body);
    }

    public function test_pending_flows_are_capped_at_three_and_the_oldest_loses_its_state(): void
    {
        $c = new TestClient($this->app);
        $states = [];
        for ($i = 0; $i < OAuthProvider::MAX_PENDING + 1; $i++) $states[] = $this->begin($c)[0];
        $this->assertCount(OAuthProvider::MAX_PENDING, $c->session->get(OAuthProvider::SESSION_KEY));
        $r = $c->get('/oauth/callback/stub', ['state' => $states[0], 'code' => 'c']);
        $this->assertSame('/auth/login?oauth=failed', $this->loc($r), 'the evicted tab has to start again');
        $this->assertSame('/', $this->loc($c->get('/oauth/callback/stub', ['state' => $states[3], 'code' => 'c'])), 'the newest still works');
    }

    public function test_a_new_verified_identity_creates_an_account_and_logs_in(): void
    {
        $c = new TestClient($this->app);
        [$state] = $this->begin($c);
        $r = $c->get('/oauth/callback/stub', ['state' => $state, 'code' => 'good']);
        $this->assertSame('/', $this->loc($r));
        $this->assertHardened($r);
        $this->assertNotNull($c->session->get('user_id'));
        $user = $this->db->one('SELECT email, is_admin FROM users WHERE email = ?', ['new@example.net']);
        $this->assertNotNull($user);
        $this->assertSame(0, (int) $user['is_admin'], 'a provider sign-up is never an admin');
    }

    public function test_a_state_works_once_only(): void
    {
        $c = new TestClient($this->app);
        [$state] = $this->begin($c);
        $this->assertSame('/', $this->loc($c->get('/oauth/callback/stub', ['state' => $state, 'code' => 'c'])));
        $replay = $c->get('/oauth/callback/stub', ['state' => $state, 'code' => 'c']);
        $this->assertSame('/auth/login?oauth=failed', $this->loc($replay));
        $this->assertHardened($replay);
    }

    public function test_missing_unknown_and_empty_states_all_fail_the_same_way(): void
    {
        $c = new TestClient($this->app);
        $this->begin($c);
        foreach ([[], ['state' => ''], ['state' => 'nope', 'code' => 'c'], ['state' => str_repeat('0', 64)], ['code' => 'only-a-code']] as $q) {
            $r = $c->get('/oauth/callback/stub', $q);
            $this->assertSame('/auth/login?oauth=failed', $this->loc($r), json_encode($q));
            $this->assertHardened($r);
        }
        $this->assertCount(1, $c->session->get(OAuthProvider::SESSION_KEY), 'a stranger guessing states cancels nobody\'s pending flow');
    }

    public function test_a_state_started_for_one_provider_cannot_finish_another(): void
    {
        $c = new TestClient($this->app);
        [$state] = $this->begin($c, 'stub');
        $r = $c->get('/oauth/callback/other', ['state' => $state, 'code' => 'c']);
        $this->assertSame('/auth/login?oauth=failed', $this->loc($r));
        $this->assertNull($c->session->get('user_id'));
    }

    public function test_an_expired_flow_is_refused(): void
    {
        $c = new TestClient($this->app);
        [$state] = $this->begin($c);
        $flows = $c->session->get(OAuthProvider::SESSION_KEY);
        $flows[0]['created'] = time() - OAuthProvider::STATE_TTL - 1;
        $c->session->set(OAuthProvider::SESSION_KEY, $flows);
        $this->assertSame('/auth/login?oauth=failed', $this->loc($c->get('/oauth/callback/stub', ['state' => $state, 'code' => 'c'])));
        $this->assertNull($c->session->get('user_id'));
    }

    public function test_a_flow_cannot_cross_a_login_or_a_logout(): void
    {
        $guest = new TestClient($this->app);
        [$s1] = $this->begin($guest);
        $guest->actingAs(1);
        $this->assertSame('/auth/login?oauth=failed', $this->loc($guest->get('/oauth/callback/stub', ['state' => $s1, 'code' => 'c'])), 'started as a guest, finished signed in');

        $member = (new TestClient($this->app))->actingAs(1);
        [$s2] = $this->begin($member);
        $member->session->forget('user_id');
        $this->assertSame('/auth/login?oauth=failed', $this->loc($member->get('/oauth/callback/stub', ['state' => $s2, 'code' => 'c'])), 'started signed in, finished as a guest');
    }

    public function test_a_provider_that_answers_badly_fails_closed(): void
    {
        $cases = [
            'token endpoint error' => ['token_status' => 500],
            'token without access_token' => ['token' => ['token_type' => 'bearer']],
            'token not an object' => ['token' => 'nope'],
            'user endpoint error' => ['user_status' => 403],
            'user without a subject' => ['user' => ['email' => 'a@example.net']],
            'empty subject' => ['user' => ['sub' => '', 'email' => 'a@example.net']],
        ];
        foreach ($cases as $why => $state) {
            self::$idp->with($state);
            $c = new TestClient($this->app);
            [$s] = $this->begin($c);
            $r = $c->get('/oauth/callback/stub', ['state' => $s, 'code' => 'c']);
            $this->assertSame('/auth/login?oauth=failed', $this->loc($r), $why);
            $this->assertNull($c->session->get('user_id'), $why);
        }
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM users')['n'], 'no account appeared from a failed sign-in');
    }

    public function test_an_email_that_already_has_a_local_account_is_refused_not_merged(): void
    {
        self::$idp->with(['user' => ['sub' => 'attacker-uid', 'email' => 'BOSS@example.com', 'email_verified' => true]]);
        $c = new TestClient($this->app);
        [$s] = $this->begin($c);
        $r = $c->get('/oauth/callback/stub', ['state' => $s, 'code' => 'c']);
        $this->assertSame('/auth/login?oauth=refused', $this->loc($r));
        $this->assertHardened($r);
        $this->assertNull($c->session->get('user_id'));
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM oauth_identities')['n']);
    }

    public function test_an_unverified_or_missing_email_cannot_create_an_account(): void
    {
        foreach ([['sub' => 'u1', 'email' => 'x@example.net', 'email_verified' => false], ['sub' => 'u2'], ['sub' => 'u3', 'email' => 'x@example.net', 'email_verified' => 'false']] as $user) {
            self::$idp->with(['user' => $user]);
            $c = new TestClient($this->app);
            [$s] = $this->begin($c);
            $this->assertSame('/auth/login?oauth=refused', $this->loc($c->get('/oauth/callback/stub', ['state' => $s, 'code' => 'c'])), json_encode($user));
        }
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM users')['n']);
    }

    public function test_a_string_true_marker_counts_as_verified(): void
    {
        self::$idp->with(['user' => ['sub' => 'u9', 'email' => 'str@example.net', 'email_verified' => 'true']]);
        $c = new TestClient($this->app);
        [$s] = $this->begin($c);
        $this->assertSame('/', $this->loc($c->get('/oauth/callback/stub', ['state' => $s, 'code' => 'c'])));
    }

    public function test_a_signed_in_user_links_a_provider_and_it_then_signs_them_in_as_a_guest(): void
    {
        self::$idp->with(['user' => ['sub' => 'boss-uid']]);
        $c = (new TestClient($this->app))->actingAs(1);
        [$s] = $this->begin($c);
        $this->assertSame('/', $this->loc($c->get('/oauth/callback/stub', ['state' => $s, 'code' => 'c'])));
        $this->assertSame(1, (int) $this->db->one("SELECT user_id FROM oauth_identities WHERE provider = 'stub' AND provider_uid = 'boss-uid'")['user_id']);

        $guest = new TestClient($this->app);
        [$s2] = $this->begin($guest);
        $this->assertSame('/', $this->loc($guest->get('/oauth/callback/stub', ['state' => $s2, 'code' => 'c'])));
        $this->assertSame(1, $guest->session->get('user_id'), 'the identity row is the login key');
    }

    public function test_a_provider_identity_owned_by_another_user_is_not_taken_over(): void
    {
        $this->db->query('INSERT INTO users (email, password_hash, is_admin) VALUES (?, ?, 0)', ['other@example.com', password_hash('x-password-1', PASSWORD_DEFAULT)]);
        $this->db->query("INSERT INTO oauth_identities (provider, provider_uid, user_id) VALUES ('stub', 'shared-uid', 2)");
        self::$idp->with(['user' => ['sub' => 'shared-uid']]);
        $c = (new TestClient($this->app))->actingAs(1);
        [$s] = $this->begin($c);
        $r = $c->get('/oauth/callback/stub', ['state' => $s, 'code' => 'c']);
        $this->assertSame('/auth/login?oauth=refused', $this->loc($r));
        $this->assertSame(2, (int) $this->db->one("SELECT user_id FROM oauth_identities WHERE provider_uid = 'shared-uid'")['user_id']);
    }

    public function test_a_numeric_string_user_id_in_the_session_binds_the_flow_to_that_account(): void
    {
        $c = (new TestClient($this->app))->actingAs(1);
        $c->session->set('user_id', '1');
        $this->begin($c);
        $this->assertSame(1, $c->session->get(OAuthProvider::SESSION_KEY)[0]['principal']);
    }

    public function test_the_callback_accepts_a_cross_site_post_the_way_a_form_post_provider_sends_it(): void
    {
        self::$idp->with(['user' => ['sub' => 'post-uid', 'email' => 'post@example.net', 'email_verified' => true]]);
        $c = new TestClient($this->app);
        [$s] = $this->begin($c);
        $r = $c->post('/oauth/callback/stub', ['state' => $s, 'code' => 'c'], ['sec-fetch-site' => 'cross-site']);
        $this->assertSame('/', $this->loc($r));
        $this->assertNotNull($c->session->get('user_id'));
        $this->assertSame(403, $c->post('/auth/attempt', ['email' => 'a', 'password' => 'b'], ['sec-fetch-site' => 'cross-site'])->status, 'only the callback is open cross-site');
    }

    public function test_start_is_get_only_and_the_callback_takes_get_and_post_only(): void
    {
        $c = new TestClient($this->app);
        $this->assertSame(405, $c->post('/oauth/start/stub')->status);
        $this->assertSame(405, $c->request('DELETE', '/oauth/callback/stub')->status);
    }
}
