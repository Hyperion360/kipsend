<?php // tests/NotFoundTest.php
namespace App\Tests;
use PHPUnit\Framework\TestCase;

/** Runs the real front controller, where the framework's bare 404 is turned into a page. */
final class NotFoundTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-404-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $root = dirname(__DIR__);
        $p = proc_open([PHP_BINARY, 'bin/kip', 'migrate'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, ['KIP_DATA_DIR' => $this->dir, 'PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($p);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]); fclose($pipes[2]);
        $this->assertSame(0, proc_close($p));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    /** @return array{string,int} the body and the status */
    private function get(string $uri, string $accept, string $method = 'GET'): array
    {
        $root = dirname(__DIR__);
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_ACCEPT' => $accept];
        $code = '$_SERVER=' . var_export($server, true) . '+$_SERVER;chdir(' . var_export($root . '/public', true) . ');'
            . 'register_shutdown_function(function () { echo "\nSTATUS ", http_response_code(); });require "index.php";';
        $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, ['KIP_DATA_DIR' => $this->dir, 'PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]); fclose($pipes[2]);
        proc_close($p);
        [$body, $status] = explode("\nSTATUS ", $out) + [1 => '0'];
        return [$body, (int) $status];
    }

    public function test_a_browser_at_an_unknown_address_gets_a_page_with_a_way_back(): void
    {
        [$body, $status] = $this->get('/no-such-page', 'text/html,application/xhtml+xml');
        $this->assertSame(404, $status);
        $this->assertStringContainsString('<h1>Page Not Found</h1>', $body);
        $this->assertStringContainsString('href="/">Go to the start page</a>', $body);
        $this->assertStringNotContainsString('>Log In</a>', $body);
    }

    public function test_a_dead_unsubscribe_link_says_how_to_stop_the_mail(): void
    {
        [$body, $status] = $this->get('/u/not-a-token', 'text/html');
        $this->assertSame(404, $status);
        $this->assertStringContainsString('<h1>This Link Does Not Work</h1>', $body);
        $this->assertStringContainsString('Ask the sender to remove you.', $body);
    }

    public function test_pressing_the_button_on_a_link_that_has_since_died_gets_the_same_page(): void
    {
        [$body, $status] = $this->get('/u/not-a-token', 'text/html', 'POST');
        $this->assertSame(404, $status);
        $this->assertStringContainsString('Ask the sender to remove you.', $body);
    }

    public function test_a_program_gets_the_short_answer(): void
    {
        $this->assertSame(['Page not found', 404], $this->get('/no-such-page', 'application/json'));
    }
}
