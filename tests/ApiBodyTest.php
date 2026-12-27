<?php // tests/ApiBodyTest.php
namespace App\Tests;
use PHPUnit\Framework\TestCase;

/** Runs the real front controller on a loopback port: the order of the body and key checks is wired there. */
final class ApiBodyTest extends TestCase
{
    private string $dir;
    private int $port;
    /** @var resource */
    private $server;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-apibody-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $root = dirname(__DIR__);
        $db = new \Kip\Database('sqlite:' . $this->dir . '/data.sqlite');
        (new \Kip\Migrations\Migrator($db, $root . '/app/migrations'))->migrate();
        $this->key = (new \App\Mail\ApiKeys($db))->create('site');

        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', "$root/public", "$root/public/index.php"],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root,
            ['KIP_DATA_DIR' => $this->dir, 'PATH' => (string) getenv('PATH')]);
        // The server announces itself on stderr once it is listening; the read blocks until then.
        fgets($pipes[2]);
    }

    private string $key;

    protected function tearDown(): void
    {
        proc_terminate($this->server, 9);
        proc_close($this->server);
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    /** @return array{int,string} status and body */
    private function post(string $body, ?string $key, string $path = '/v1/send'): array
    {
        $headers = "Content-Type: application/json\r\n" . ($key === null ? '' : "Authorization: Bearer $key\r\n");
        $out = (string) file_get_contents("http://127.0.0.1:{$this->port}$path", false,
            stream_context_create(['http' => ['method' => 'POST', 'header' => $headers, 'content' => $body, 'ignore_errors' => true]]));
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), $out];
    }

    public function test_a_caller_without_a_working_key_has_its_body_left_unread(): void
    {
        // Broken JSON shows the difference: parsing it at all would answer 400.
        foreach ([null, 'ks_' . str_repeat('0', 40)] as $key) {
            [$status, $out] = $this->post('{"to": ', $key);
            $this->assertSame(401, $status, $out);
            $this->assertStringContainsString('"unauthorized"', $out);
        }
    }

    public function test_the_api_answers_at_one_spelling_of_its_address(): void
    {
        // The router reads /v-1 and /v_1 as the same controller, past every rule written for /v1.
        foreach (['/v-1/send', '/v_1/send', '/v-1/messages/1'] as $path) {
            [$status, $out] = $this->post('{"to": ', $this->key, $path);
            $this->assertSame(404, $status, "$path $out");
        }
    }

    public function test_a_caller_with_a_key_still_has_its_body_checked(): void
    {
        [$status, $out] = $this->post('{"to": ', $this->key);
        $this->assertSame(400, $status, $out);

        // A parsed body reaches the sending rules, which answer for the missing fields.
        [$status, $out] = $this->post('{"subject": "hello"}', $this->key);
        $this->assertStringContainsString('"error"', $out);
        $this->assertStringNotContainsString('invalid_json', $out);
        $this->assertNotSame(401, $status, $out);
    }
}
