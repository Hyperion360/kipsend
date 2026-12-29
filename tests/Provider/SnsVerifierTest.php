<?php // tests/Provider/SnsVerifierTest.php
namespace App\Tests\Provider;
use App\Provider\SnsVerifier;
use PHPUnit\Framework\TestCase;

final class SnsVerifierTest extends TestCase
{
    private const CERT_URL = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem';
    private string $certPem;
    private $key;

    protected function setUp(): void
    {
        $cfg = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $this->key = openssl_pkey_new($cfg);
        $csr = openssl_csr_new(['commonName' => 'sns.test'], $this->key, $cfg);
        $cert = openssl_csr_sign($csr, null, $this->key, 1, $cfg);
        openssl_x509_export($cert, $pem);
        $this->certPem = $pem;
    }

    private function notification(): array
    {
        return ['Type' => 'Notification', 'MessageId' => 'm-1', 'TopicArn' => 'arn:aws:sns:us-east-1:1:t',
            'Message' => '{"eventType":"Delivery"}', 'Timestamp' => '2026-11-14T10:00:00.000Z', 'SignatureVersion' => '1'];
    }

    private function signed(array $m, ?string $url = null, int $algo = OPENSSL_ALGO_SHA1): array
    {
        $fields = $m['Type'] === 'Notification'
            ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        $s = '';
        foreach ($fields as $f) if (isset($m[$f])) $s .= $f . "\n" . $m[$f] . "\n";
        openssl_sign($s, $sig, $this->key, $algo);
        $m['Signature'] = base64_encode($sig);
        $m['SigningCertURL'] = $url ?? self::CERT_URL;
        return $m;
    }

    private function verifier(): SnsVerifier { return new SnsVerifier(fn() => $this->certPem); }

    public function test_a_correctly_signed_notification_verifies(): void
    {
        $fetchedUrl = null;
        $v = new SnsVerifier(function (string $u) use (&$fetchedUrl) { $fetchedUrl = $u; return $this->certPem; });
        $this->assertTrue($v->verify($this->signed($this->notification())));
        $this->assertSame(self::CERT_URL, $fetchedUrl);
    }

    public function test_a_notification_with_a_subject_verifies(): void
    {
        $m = $this->notification(); $m['Subject'] = 'Hello';
        $this->assertTrue($this->verifier()->verify($this->signed($m)));
    }

    public function test_a_subscription_confirmation_verifies(): void
    {
        $m = ['Type' => 'SubscriptionConfirmation', 'MessageId' => 'm-2', 'TopicArn' => 'arn:x', 'Message' => 'hi',
            'Timestamp' => '2026-11-14T10:00:00.000Z', 'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?a=b', 'Token' => 'tok', 'SignatureVersion' => '1'];
        $this->assertTrue($this->verifier()->verify($this->signed($m)));
    }

    public function test_a_tampered_message_fails(): void
    {
        $m = $this->signed($this->notification());
        $m['Message'] = '{"eventType":"Bounce"}';
        $this->assertFalse($this->verifier()->verify($m));
    }

    public function test_a_tampered_subject_fails(): void
    {
        $m = $this->signed($this->notification());
        $m['Subject'] = 'injected';
        $this->assertFalse($this->verifier()->verify($m));
    }

    public function test_a_signature_from_a_different_key_fails(): void
    {
        $other = openssl_pkey_new(['private_key_bits' => 2048]);
        $m = $this->signed($this->notification());
        $s = "Message\n{$m['Message']}\nMessageId\nm-1\nTimestamp\n{$m['Timestamp']}\nTopicArn\n{$m['TopicArn']}\nType\nNotification\n";
        openssl_sign($s, $sig, $other, OPENSSL_ALGO_SHA1);
        $m['Signature'] = base64_encode($sig);
        $this->assertFalse($this->verifier()->verify($m));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileCertUrls')]
    public function test_hostile_cert_urls_are_rejected_before_any_fetch(string $url): void
    {
        $fetched = false;
        $v = new SnsVerifier(function () use (&$fetched) { $fetched = true; return $this->certPem; });
        $this->assertFalse($v->verify($this->signed($this->notification(), $url)));
        $this->assertFalse($fetched);
    }

    public function test_every_shape_of_region_name_is_trusted(): void
    {
        foreach (['us-east-1', 'ap-southeast-2', 'us-gov-west-1', 'cn-north-1'] as $region) {
            $suffix = str_starts_with($region, 'cn-') ? '.cn' : '';
            $this->assertTrue(SnsVerifier::trustedCertUrl("https://sns.$region.amazonaws.com$suffix/x.pem"), $region);
        }
    }

    public static function hostileCertUrls(): array
    {
        return [
            'http' => ['http://sns.us-east-1.amazonaws.com/x.pem'],
            'lookalike' => ['https://sns.us-east-1.amazonaws.com.evil.test/x.pem'],
            'userinfo' => ['https://sns.us-east-1.amazonaws.com@evil.test/x.pem'],
            'port' => ['https://sns.us-east-1.amazonaws.com:8443/x.pem'],
            'wrong service' => ['https://s3.us-east-1.amazonaws.com/x.pem'],
            'not pem' => ['https://sns.us-east-1.amazonaws.com/x.php'],
            'pem only in query' => ['https://sns.us-east-1.amazonaws.com/x.php?a=.pem'],
            'trailing newline host' => ["https://sns.us-east-1.amazonaws.com\n/x.pem"],
            'query string' => ['https://sns.us-east-1.amazonaws.com/x.pem?n=1'],
            'fragment' => ['https://sns.us-east-1.amazonaws.com/x.pem#f'],
            'trailing newline' => ["https://sns.us-east-1.amazonaws.com/x.pem\n"],
            'empty' => [''],
            'bucket named sns' => ['https://sns.s3.amazonaws.com/x.pem'],
            'regional bucket host' => ['https://sns.s3-us-west-2.amazonaws.com/x.pem'],
        ];
    }

    public function test_unknown_signature_version_fails(): void
    {
        $m = $this->notification(); $m['SignatureVersion'] = '3';
        $this->assertFalse($this->verifier()->verify($this->signed($m)));
    }

    public function test_version_2_uses_sha256(): void
    {
        $m = $this->notification(); $m['SignatureVersion'] = '2';
        $this->assertTrue($this->verifier()->verify($this->signed($m, null, OPENSSL_ALGO_SHA256)));
    }

    public function test_version_2_rejects_a_sha1_signature(): void
    {
        $m = $this->notification(); $m['SignatureVersion'] = '2';
        $this->assertFalse($this->verifier()->verify($this->signed($m, null, OPENSSL_ALGO_SHA1)));
    }

    public function test_unknown_type_fails(): void
    {
        $m = $this->notification(); $m['Type'] = 'Other';
        $this->assertFalse($this->verifier()->verify($this->signed($m)));
    }

    public function test_missing_fields_fail_without_exception(): void
    {
        foreach (['Signature', 'SigningCertURL', 'Timestamp', 'Message', 'MessageId', 'TopicArn', 'Type', 'SignatureVersion'] as $drop) {
            $m = $this->signed($this->notification());
            unset($m[$drop]);
            $this->assertFalse($this->verifier()->verify($m), "dropping $drop");
        }
    }

    public function test_non_string_fields_fail(): void
    {
        $m = $this->signed($this->notification());
        $m['Message'] = ['x'];
        $this->assertFalse($this->verifier()->verify($m));
    }

    public function test_bad_base64_fails(): void
    {
        $m = $this->signed($this->notification());
        $m['Signature'] = '!!!not base64!!!';
        $this->assertFalse($this->verifier()->verify($m));
    }

    public function test_a_cert_fetch_returning_null_fails(): void
    {
        $this->assertFalse((new SnsVerifier(fn() => null))->verify($this->signed($this->notification())));
    }

    public function test_a_garbage_cert_fails_without_exception(): void
    {
        $this->assertFalse((new SnsVerifier(fn() => 'not a cert'))->verify($this->signed($this->notification())));
    }
}
