<?php // tests/Ops/AdminGuardWiringTest.php
namespace App\Tests\Ops;
use PHPUnit\Framework\TestCase;

/** Runs the real front controller, because the test client skips public/index.php where the guard is wired in. */
final class AdminGuardWiringTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-wiring-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($all as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        @rmdir($this->dir);
    }

    /**
     * @param array<string, string|int> $session the signed-in session, or [] for a visitor
     * @param array<string, string>     $post
     */
    private function request(string $method, string $uri, array $session = ['user_id' => 1], array $post = []): string
    {
        $root = dirname(__DIR__, 2);
        $code = '$_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . ';$_SERVER["REQUEST_URI"]=' . var_export($uri, true)
            . ';$_SERVER["SCRIPT_NAME"]="/index.php";$_SERVER["REMOTE_ADDR"]="127.0.0.1";$_SERVER["HTTP_HOST"]="localhost";'
            . 'register_shutdown_function(function(){echo "\nSTATUS=",http_response_code();});'
            . ($session === [] ? '' : 'ini_set("session.save_path",' . var_export($this->dir, true) . ');session_start();$_SESSION=' . var_export($session, true) . ';')
            . '$_POST=' . var_export($post, true) . ';'
            . 'chdir(' . var_export($root . '/public', true) . ');require "index.php";';
        $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, ['KIP_DATA_DIR' => $this->dir, 'PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]); fclose($pipes[2]);
        proc_close($p);
        return $out;
    }

    public function test_the_front_controller_refuses_the_row_editor_for_domains_before_the_app_boots(): void
    {
        $this->assertStringContainsString('The row editor is closed for them.', $this->request('GET', '/admin/edit/domains/1'));
    }

    public function test_the_front_controller_refuses_a_posted_update_to_webhooks(): void
    {
        $this->assertStringContainsString('The row editor is closed for them.', $this->request('POST', '/admin/update/webhooks/1'));
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in_instead_of_being_told_about_the_editor(): void
    {
        foreach (['GET /admin/edit/domains/1', 'POST /admin/update/webhooks/1', 'GET /admin/browse/webhooks', 'GET /admin/browse/users?page[]=1'] as $line) {
            [$method, $uri] = explode(' ', $line);
            $out = $this->request($method, $uri, []);
            $this->assertMatchesRegularExpression('/STATUS=30[23]$/', $out, $line);
            $this->assertStringNotContainsString('dashboard', $out, $line);
        }
    }

    public function test_deleting_a_signing_key_in_the_row_editor_takes_it_out_of_the_signing_tables(): void
    {
        $root = dirname(__DIR__, 2);
        $db = new \Kip\Database('sqlite:' . $this->dir . '/data.sqlite');
        foreach (glob($root . '/app/migrations/*.php') ?: [] as $f) (require $f)->up($db);
        $hash = password_hash('a long unrelated sentence', PASSWORD_DEFAULT);
        $db->query("INSERT INTO users (id, email, password_hash, is_admin) VALUES (1, 'admin@example.test', ?, 1)", [$hash]);
        $db->query("INSERT INTO domains (id, name, bounce_domain, status, created_at) VALUES (1, 'gone.test', 'bounces.gone.test', 'active', '2026-01-01 00:00:00')");
        $db->query("INSERT INTO dkim_keys (id, domain_id, selector, private_key_path, public_key, status, created_at) VALUES (1, 1, 's1', '/k/s1', 'p', 'active', '2026-01-01 00:00:00')");
        mkdir($this->dir . '/dkim');
        file_put_contents($this->dir . '/dkim/SigningTable', "*@gone.test s1._domainkey.gone.test\n");
        $admin = ['user_id' => 1, 'pwd_epoch' => substr($hash, 0, \Kip\Auth::EPOCH_LEN), '_csrf' => 't'];

        // A visitor is sent to sign in, which deletes and rewrites nothing.
        $this->request('POST', '/admin/delete/dkim_keys/1', [], ['_token' => 't']);
        $this->assertSame("*@gone.test s1._domainkey.gone.test\n", file_get_contents($this->dir . '/dkim/SigningTable'));

        $out = $this->request('POST', '/admin/delete/dkim_keys/1', $admin, ['_token' => 't']);

        $this->assertStringEndsWith('STATUS=302', $out);
        $this->assertNull($db->one('SELECT id FROM dkim_keys'), 'the row is deleted');
        $this->assertSame('', file_get_contents($this->dir . '/dkim/SigningTable'));
        $this->assertFileExists($this->dir . '/postfix/' . \App\Mail\SenderDomains::FILE);
    }

    public function test_the_front_controller_does_not_refuse_an_ordinary_page(): void
    {
        $this->assertStringNotContainsString('The row editor is closed for them.', $this->request('GET', '/auth/login'));
    }
}
