<?php // tests/Provider/Acs/AcsSignerTest.php
namespace App\Tests\Provider\Acs;
use App\Provider\Acs\AcsSigner;
use PHPUnit\Framework\TestCase;

final class AcsSignerTest extends TestCase
{
    public function testSignsMethodPathDateHostAndBodyHash(): void
    {
        $key = base64_encode('0123456789abcdef0123456789abcdef');
        $body = '{"a":1}';
        $now = 1794000000;
        $date = gmdate('D, d M Y H:i:s', $now) . ' GMT';
        $hash = base64_encode(hash('sha256', $body, true));
        $expected = base64_encode(hash_hmac('sha256', "POST\n/emails:send?api-version=2023-03-31\n$date;kip.communication.azure.com;$hash", '0123456789abcdef0123456789abcdef', true));

        $h = (new AcsSigner($key))->sign('POST', '/emails:send?api-version=2023-03-31', 'kip.communication.azure.com', $body, $now);

        $this->assertSame($date, $h['x-ms-date']);
        $this->assertSame($hash, $h['x-ms-content-sha256']);
        $this->assertSame('HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=' . $expected, $h['Authorization']);
    }

    public function testRefusesAKeyThatIsNotBase64WithoutEchoingIt(): void
    {
        try { (new AcsSigner('not base64 !!'))->sign('POST', '/x', 'h', '', 1); $this->fail('should throw'); }
        catch (\InvalidArgumentException $e) { $this->assertStringNotContainsString('not base64', $e->getMessage()); }
    }

    public function testEmptyKeyIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new AcsSigner(''))->sign('POST', '/x', 'h', '', 1);
    }
}
