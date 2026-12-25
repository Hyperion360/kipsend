<?php // tests/Provider/Ses/SigV4Test.php
namespace App\Tests\Provider\Ses;

use App\Provider\Ses\SigV4;
use PHPUnit\Framework\TestCase;

/**
 * The expected signatures are the published worked examples at
 * https://docs.aws.amazon.com/AmazonS3/latest/developerguide/sig-v4-header-based-auth.html
 * The credentials are AWS's documented example keys, not real ones.
 */
final class SigV4Test extends TestCase
{
    private const KEY = 'AKIAIOSFODNN7EXAMPLE';
    private const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
    private const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    private function now(): int
    {
        return (int) gmmktime(0, 0, 0, 5, 24, 2013);
    }

    private function sign(string $method, string $url, array $headers, string $body, ?string $token = null): array
    {
        return (new SigV4(self::KEY, self::SECRET, $token))->headers($method, $url, $headers, $body, 'us-east-1', 's3', $this->now());
    }

    private function authorization(string $signed, string $signature): string
    {
        return 'AWS4-HMAC-SHA256 Credential=' . self::KEY . "/20130524/us-east-1/s3/aws4_request,SignedHeaders=$signed,Signature=$signature";
    }

    public function test_get_object_example(): void
    {
        $out = $this->sign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', ['Range' => 'bytes=0-9', 'x-amz-content-sha256' => self::EMPTY_HASH], '');
        $this->assertSame('20130524T000000Z', $out['X-Amz-Date']);
        $this->assertSame('bytes=0-9', $out['Range']);
        $this->assertArrayNotHasKey('X-Amz-Security-Token', $out);
        $this->assertSame($this->authorization('host;range;x-amz-content-sha256;x-amz-date', 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41'), $out['Authorization']);
    }

    public function test_put_object_example_signs_the_body(): void
    {
        $body = 'Welcome to Amazon S3.';
        $out = $this->sign('PUT', 'https://examplebucket.s3.amazonaws.com/test%24file.text', [
            'Date' => 'Fri, 24 May 2013 00:00:00 GMT',
            'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
            'x-amz-content-sha256' => hash('sha256', $body),
        ], $body);
        $this->assertSame($this->authorization('date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class', '98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd'), $out['Authorization']);
    }

    public function test_bucket_lifecycle_example_has_a_valueless_query_parameter(): void
    {
        $out = $this->sign('GET', 'https://examplebucket.s3.amazonaws.com/?lifecycle', ['x-amz-content-sha256' => self::EMPTY_HASH], '');
        $this->assertSame($this->authorization('host;x-amz-content-sha256;x-amz-date', 'fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543'), $out['Authorization']);
    }

    public function test_the_session_token_is_sent_and_signed(): void
    {
        $url = 'https://examplebucket.s3.amazonaws.com/test.txt';
        $plain = $this->sign('GET', $url, [], '');
        $withToken = $this->sign('GET', $url, [], '', 'example-session-token');
        $this->assertSame('example-session-token', $withToken['X-Amz-Security-Token']);
        $this->assertStringContainsString('SignedHeaders=host;x-amz-date;x-amz-security-token,', $withToken['Authorization']);
        $signature = fn(array $h) => substr($h['Authorization'], -64);
        $this->assertNotSame($signature($plain), $signature($withToken));
        $this->assertNotSame($signature($withToken), $signature($this->sign('GET', $url, [], '', 'another-token')));
    }
}
