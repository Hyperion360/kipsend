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
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    private function request(string $method, string $uri): string
    {
        $root = dirname(__DIR__, 2);
        $code = '$_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . ';$_SERVER["REQUEST_URI"]=' . var_export($uri, true)
            . ';$_SERVER["SCRIPT_NAME"]="/index.php";$_SERVER["REMOTE_ADDR"]="127.0.0.1";$_SERVER["HTTP_HOST"]="localhost";'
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

    public function test_the_front_controller_does_not_refuse_an_ordinary_page(): void
    {
        $this->assertStringNotContainsString('The row editor is closed for them.', $this->request('GET', '/auth/login'));
    }
}
