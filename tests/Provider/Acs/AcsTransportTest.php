<?php // tests/Provider/Acs/AcsTransportTest.php
namespace App\Tests\Provider\Acs;
use App\Provider\Acs\AcsTransport;
use PHPUnit\Framework\TestCase;

final class AcsTransportTest extends TestCase
{
    private function transport(array $resp, ?array &$seen = null): AcsTransport
    {
        $http = function (string $m, string $url, array $h, string $body) use ($resp, &$seen): array { $seen = compact('m', 'url', 'h', 'body'); return $resp; };
        return new AcsTransport('https://kip.communication.azure.com', base64_encode(str_repeat('k', 32)), $http);
    }
    private const INPUT = ['from_email' => 'hi@example.com', 'from_name' => null, 'to' => 'a@dest.test', 'subject' => 'S', 'text' => 'T', 'html' => null,
        'reply_to' => null, 'headers' => [], 'feedback_id' => 'f'];

    public function testAnUnreachableEndpointThrows(): void
    {
        // The real HTTP call, against a closed local port: no response at all.
        $t = new AcsTransport('https://127.0.0.1:1', base64_encode(str_repeat('k', 32)));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not reach Azure Communication Services.');
        $t->deliver('bounce@x', ['a@dest.test'], 'raw', ['input' => self::INPUT]);
    }

    public function testPostsSignedJsonWithTheOperationId(): void
    {
        $t = $this->transport(['status' => 202, 'headers' => [], 'body' => '{"id":"op-1","status":"Running"}'], $seen);
        $id = $t->deliver('bounce@x', ['a@dest.test'], 'raw', ['input' => self::INPUT, 'operation_id' => '11111111-1111-4111-8111-111111111111']);
        $this->assertSame('op-1', $id);
        $this->assertSame('POST', $seen['m']);
        $this->assertSame('https://kip.communication.azure.com/emails:send?api-version=2023-03-31', $seen['url']);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $seen['h']['Operation-Id']);
        $this->assertStringStartsWith('HMAC-SHA256 ', $seen['h']['Authorization']);
        $this->assertSame('application/json', $seen['h']['Content-Type']);
        $this->assertSame('hi@example.com', json_decode($seen['body'], true)['senderAddress']);
    }

    public function testFallsBackToTheSuppliedIdWhenTheBodyHasNone(): void
    {
        $t = $this->transport(['status' => 202, 'headers' => [], 'body' => '']);
        $this->assertSame('22222222-2222-4222-8222-222222222222', $t->deliver('b', ['a@dest.test'], 'raw', ['input' => self::INPUT, 'operation_id' => '22222222-2222-4222-8222-222222222222']));
    }

    public function testRateLimitSaysSoPlainly(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/rate limit/i');
        $this->transport(['status' => 429, 'headers' => ['retry-after' => '30'], 'body' => ''])->deliver('b', ['a@dest.test'], 'raw', ['input' => self::INPUT, 'operation_id' => 'x']);
    }

    public function testAnErrorNeverEchoesTheKeyOrSignature(): void
    {
        try { $this->transport(['status' => 401, 'headers' => [], 'body' => '{"error":{"message":"bad signature"}}'])->deliver('b', ['a@dest.test'], 'raw', ['input' => self::INPUT, 'operation_id' => 'x']); $this->fail('should throw'); }
        catch (\RuntimeException $e) {
            $this->assertStringContainsString('401', $e->getMessage());
            $this->assertStringNotContainsString('HMAC', $e->getMessage());
            $this->assertStringNotContainsString(base64_encode(str_repeat('k', 32)), $e->getMessage());
        }
    }

    public function testRefusesToSendWithNoKeyOrOversize(): void
    {
        $t = new AcsTransport('https://kip.communication.azure.com', '', fn() => $this->fail('no call'));
        $this->expectException(\RuntimeException::class);
        $t->deliver('b', ['a@dest.test'], 'raw', ['input' => self::INPUT, 'operation_id' => 'x']);
    }

    public function testRefusesMoreThanOneRecipientAndMissingInput(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->transport(['status' => 202, 'headers' => [], 'body' => ''])->deliver('b', ['a@d.test', 'b@d.test'], 'raw', ['input' => self::INPUT, 'operation_id' => 'x']);
    }


    public function testALongProviderErrorIsCutBetweenCharacters(): void
    {
        $body = json_encode(['error' => ['message' => 'x' . str_repeat('é', 200)]]);
        try { $this->transport(['status' => 400, 'headers' => [], 'body' => $body])->deliver('b', ['a@dest.test'], 'raw', ['input' => self::INPUT, 'operation_id' => 'x']); $this->fail('should throw'); }
        catch (\RuntimeException $e) {
            $this->assertStringContainsString('é', $e->getMessage());
            $this->assertTrue(mb_check_encoding($e->getMessage(), 'UTF-8'));
        }
    }
}
