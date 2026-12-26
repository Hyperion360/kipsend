<?php // tests/Provider/HttpsTest.php
namespace App\Tests\Provider;

use App\Tests\Support\FakeHttps;
use PHPUnit\Framework\TestCase;

/** The real provider HTTP call, run in a child process against a local stand-in. */
final class HttpsTest extends TestCase
{
    private FakeHttps $api;

    protected function setUp(): void
    {
        $this->api = new FakeHttps(['api.example.test'], [
            'GET /moved' => ['status' => 302, 'headers' => [
                'Location: https://api.example.test:443/elsewhere',
                'X-Amzn-ErrorType:   AlreadyExistsException:http://internal.example/coral/  ',
            ]],
            'POST /send' => ['status' => 201, 'headers' => ['Operation-Id: op-1'], 'body' => '{"ok":true}'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->api->stop();
    }

    /** @return array{status:int,body:string,headers:array<string,string>} */
    private function request(string $method, string $url, array $headers, string $body): array
    {
        $code = 'require $argv[1]; echo json_encode(App\Provider\Https::request($argv[2], $argv[3], json_decode($argv[4], true), $argv[5]));';
        $cmd = array_merge([PHP_BINARY], $this->api->phpOptions(), ['-r', $code, '--',
            dirname(__DIR__, 2) . '/vendor/autoload.php', $method, $url, json_encode($headers ?: new \stdClass()), $body]);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $this->api->env() + ['PATH' => getenv('PATH')]);
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($p), $out . $errors);
        $this->assertJson($out, $errors);
        return json_decode($out, true);
    }

    public function test_response_headers_are_named_in_lowercase_and_a_redirect_is_not_followed(): void
    {
        $r = $this->request('GET', 'https://api.example.test/moved', [], 'ignored for a GET');

        $this->assertSame(302, $r['status']);
        // The value keeps its own colons, without the padding around it.
        $this->assertSame('AlreadyExistsException:http://internal.example/coral/', $r['headers']['x-amzn-errortype']);
        $this->assertSame('https://api.example.test:443/elsewhere', $r['headers']['location']);
        $this->assertSame([['GET', '/moved', '']], array_map(fn($q) => [$q['method'], $q['path'], $q['body']], $this->api->requests()));
    }

    public function test_a_post_carries_its_headers_and_body(): void
    {
        $r = $this->request('POST', 'https://api.example.test/send', ['Content-Type' => 'application/json', 'X-Signed' => 'yes'], '{"a":1}');

        $this->assertSame(201, $r['status']);
        $this->assertSame('{"ok":true}', $r['body']);
        $this->assertSame('op-1', $r['headers']['operation-id']);
        [$sent] = $this->api->requests();
        $this->assertSame(['api.example.test', 'POST', '{"a":1}', 'application/json', 'yes'],
            [$sent['host'], $sent['method'], $sent['body'], $sent['headers']['content-type'], $sent['headers']['x-signed']]);
    }
}
