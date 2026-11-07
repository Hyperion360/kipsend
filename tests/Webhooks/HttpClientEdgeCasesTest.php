<?php // tests/Webhooks/HttpClientEdgeCasesTest.php
namespace App\Tests\Webhooks;
use App\Tests\Support\LoopbackServer;
use App\Webhooks\HttpClient;
use PHPUnit\Framework\TestCase;

/** The real webhook client against a server on 127.0.0.1 only (a throwaway built-in PHP server). */
final class HttpClientEdgeCasesTest extends TestCase
{
    private static LoopbackServer $srv;

    public static function setUpBeforeClass(): void
    {
        self::$srv = new LoopbackServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$srv->stop();
    }

    /** Both transports run the same cases: curl by default, plain streams when curl is not loaded. */
    public static function transports(): array
    {
        return ['curl' => ['curl'], 'streams' => ['stream']];
    }

    /** @return array{status:int,body:string,error:?string} */
    private function call(string $via, string $url, array $headers = [], string $body = '', ?string $ip = null, int $timeout = 5): array
    {
        $m = new \ReflectionMethod(HttpClient::class, $via);
        return $m->invoke(new HttpClient(), $url, $headers, $body, $ip, $timeout);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transports')]
    public function test_it_posts_the_exact_bytes_including_unicode_and_the_given_headers(string $via): void
    {
        $body = '{"name":"Zoë 日本語 🎉"}';
        $r = $this->call($via, self::$srv->url('/echo'), ['Content-Type: application/json', 'User-Agent: Kipsend-Webhooks/1', 'X-Kipsend-Signature: sha256=abc'], $body);
        $this->assertSame(200, $r['status']);
        $this->assertNull($r['error']);
        $echo = json_decode($r['body'], true);
        $this->assertSame('POST', $echo['method']);
        $this->assertSame($body, $echo['body']);
        $this->assertSame('application/json', $echo['type']);
        $this->assertSame('sha256=abc', $echo['sig']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transports')]
    public function test_a_redirect_is_reported_as_is_and_never_followed(string $via): void
    {
        $r = $this->call($via, self::$srv->url('/redirect'));
        $this->assertSame(302, $r['status']);
        $this->assertSame('moved', $r['body']);
        $this->assertNull($r['error'], 'a redirect is a plain answer; the dispatcher judges the status');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transports')]
    public function test_error_statuses_come_back_with_their_body(string $via): void
    {
        foreach ([400, 404, 500, 503] as $code) {
            $r = $this->call($via, self::$srv->url("/status/$code"));
            $this->assertSame($code, $r['status']);
            $this->assertSame("status $code", $r['body']);
            $this->assertNull($r['error']);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transports')]
    public function test_a_huge_reply_is_cut_at_64_kib(string $via): void
    {
        $r = $this->call($via, self::$srv->url('/big'));
        $this->assertSame(65536, strlen($r['body']));
        $this->assertSame(200, $r['status']);
        $this->assertNull($r['error'], 'stopping the read early is not an error');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transports')]
    public function test_a_pinned_address_is_connected_to_while_the_host_name_is_kept(string $via): void
    {
        $url = 'http://pinned.example.test:' . self::$srv->port . '/echo';
        $r = $this->call($via, $url, [], 'x', '127.0.0.1');
        $this->assertSame(200, $r['status'], (string) $r['error']);
        $this->assertSame('pinned.example.test:' . self::$srv->port, json_decode($r['body'], true)['host']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transports')]
    public function test_a_closed_port_is_an_error_with_status_zero(string $via): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($sock, false), 10);
        fclose($sock);
        $r = $this->call($via, "http://127.0.0.1:$port/", [], 'x');
        $this->assertSame(0, $r['status']);
        $this->assertNotEmpty($r['error']);
        $this->assertSame('', $r['body']);
    }

    public function test_curl_refuses_protocols_other_than_http_and_https(): void
    {
        if (!extension_loaded('curl')) $this->markTestSkipped('curl is not loaded');
        $r = $this->call('curl', 'file:///etc/hosts');
        $this->assertSame(0, $r['status']);
        $this->assertNotNull($r['error']);
        $this->assertSame('', $r['body'], 'no local file is ever read');
    }

    public function test_curl_sends_no_expect_header(): void
    {
        if (!extension_loaded('curl')) $this->markTestSkipped('curl is not loaded');
        $r = $this->call('curl', self::$srv->url('/echo'), [], str_repeat('a', 5000));
        $this->assertNull(json_decode($r['body'], true)['expect']);
    }

    public function test_the_invoke_entry_point_picks_a_transport_and_returns_the_documented_shape(): void
    {
        $r = (new HttpClient())(self::$srv->url('/status/204'), [], '', null, 5);
        $this->assertSame(['status', 'body', 'error'], array_keys($r));
        $this->assertSame(204, $r['status']);
    }
}
