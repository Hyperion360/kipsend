<?php // app/src/Provider/SnsVerifier.php
namespace App\Provider;

/**
 * Proves an Amazon SNS message really came from Amazon. SNS signs a fixed
 * list of fields with a key whose certificate is published on an SNS host;
 * we fetch that certificate (only from a real SNS host) and check the signature.
 * A cert URL is attacker-supplied, so it is checked before anything is fetched.
 */
final class SnsVerifier
{
    private const FIELDS = [
        'Notification' => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
        'SubscriptionConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
        'UnsubscribeConfirmation' => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
    ];

    /** @param callable(string):?string $fetchCert returns a PEM certificate for a trusted URL */
    public function __construct(private $fetchCert) {}

    public static function trustedHost(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'https') return false;
        if (isset($p['user']) || isset($p['pass']) || isset($p['port'])) return false;
        // Only a region name may follow 'sns.': 'sns.s3.amazonaws.com' is a storage bucket anyone could own.
        return preg_match('/^sns\.[a-z]{2}(-[a-z]+)+-[0-9]+\.amazonaws\.com(\.cn)?$/D', strtolower($p['host'] ?? '')) === 1;
    }

    public static function trustedCertUrl(string $url): bool
    {
        // A query or fragment would make one certificate many cache keys, so neither is allowed.
        $p = parse_url($url);
        if (!is_array($p) || isset($p['query']) || isset($p['fragment']) || str_contains($url, '?') || str_contains($url, '#')) return false;
        return self::trustedHost($url) && preg_match('/\.pem$/D', (string) parse_url($url, PHP_URL_PATH)) === 1;
    }

    /** @param array<string,mixed> $m the decoded SNS body */
    public function verify(array $m): bool
    {
        $type = $m['Type'] ?? null;
        $fields = is_string($type) ? (self::FIELDS[$type] ?? null) : null;
        $version = $m['SignatureVersion'] ?? null;
        $algo = is_string($version) ? match ($version) { '1' => OPENSSL_ALGO_SHA1, '2' => OPENSSL_ALGO_SHA256, default => null } : null;
        $url = $m['SigningCertURL'] ?? null;
        if ($fields === null || $algo === null || !is_string($url) || !is_string($m['Signature'] ?? null)) return false;
        if (!self::trustedCertUrl($url)) return false;

        $string = '';
        foreach ($fields as $f) {
            if (!isset($m[$f])) {
                if ($f === 'Subject') continue; // the only optional field
                return false;
            }
            if (!is_string($m[$f])) return false;
            $string .= $f . "\n" . $m[$f] . "\n";
        }
        $sig = base64_decode($m['Signature'], true);
        $pem = ($this->fetchCert)($url);
        if ($sig === false || $sig === '' || !is_string($pem)) return false;
        return @openssl_verify($string, $sig, $pem, $algo) === 1;
    }
}
