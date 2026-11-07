<?php // tests/Ops/FetchEdgeCasesTest.php
namespace App\Tests\Ops;
use App\Ops\Postmaster\Fetch;
use App\Tests\Support\LoopbackServer;
use PHPUnit\Framework\TestCase;

/** The reputation-pull client against a server on 127.0.0.1 only. */
final class FetchEdgeCasesTest extends TestCase
{
    private static LoopbackServer $srv;

    public static function setUpBeforeClass(): void { self::$srv = new LoopbackServer(); }
    public static function tearDownAfterClass(): void { self::$srv->stop(); }

    public function test_a_post_sends_method_headers_and_exact_unicode_body(): void
    {
        $r = (new Fetch())('POST', self::$srv->url('/echo'), ['Content-Type: application/json', 'User-Agent: kipsend-test'], '{"n":"Zoë 日本"}', 5);
        $this->assertSame(200, $r['status']);
        $this->assertNull($r['error']);
        $echo = json_decode($r['body'], true);
        $this->assertSame('POST', $echo['method']);
        $this->assertSame('{"n":"Zoë 日本"}', $echo['body']);
        $this->assertSame('kipsend-test', $echo['agent']);
    }

    public function test_a_get_with_no_body_sends_none(): void
    {
        $echo = json_decode((new Fetch())('GET', self::$srv->url('/echo'), [], null, 5)['body'], true);
        $this->assertSame('GET', $echo['method']);
        $this->assertSame('', $echo['body']);
    }

    public function test_error_statuses_are_returned_with_their_body_not_thrown(): void
    {
        foreach ([400, 401, 403, 404, 429, 500, 503] as $code) {
            $r = (new Fetch())('GET', self::$srv->url("/status/$code"), [], null, 5);
            $this->assertSame(['status' => $code, 'body' => "status $code", 'error' => null], $r);
        }
    }

    public function test_a_redirect_is_reported_not_followed(): void
    {
        $r = (new Fetch())('GET', self::$srv->url('/redirect'), [], null, 5);
        $this->assertSame(302, $r['status']);
        $this->assertSame('moved', $r['body']);
        $this->assertNull($r['error']);
    }

    public function test_a_closed_port_is_status_zero_with_a_generic_message_that_hides_the_url(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $err);
        $port = (int) explode(':', (string) stream_socket_get_name($sock, false))[1];
        fclose($sock);
        $r = (new Fetch())('GET', "http://127.0.0.1:$port/secret-key-123", [], null, 2);
        $this->assertSame(['status' => 0, 'body' => '', 'error' => 'The request failed or timed out.'], $r);
        $this->assertStringNotContainsString('secret-key-123', (string) $r['error']);
    }

    public function test_an_empty_200_is_not_mistaken_for_a_failure(): void
    {
        $r = (new Fetch())('GET', self::$srv->url('/status/200'), [], null, 5);
        $this->assertSame(200, $r['status']);
    }
}
