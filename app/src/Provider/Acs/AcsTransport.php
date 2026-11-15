<?php // app/src/Provider/Acs/AcsTransport.php
namespace App\Provider\Acs;

use App\Mail\Transport;

/**
 * Hands one message to the Azure Communication Services Email REST API.
 * The HTTP call is injectable so tests never touch the network.
 */
final class AcsTransport implements Transport
{
    private const PATH = '/emails:send?api-version=2023-03-31';
    private const MAX_BYTES = 10 * 1024 * 1024;

    /** @param callable|null $http callable(string $method, string $url, array $headers, string $body): array{status:int,headers:array<string,string>,body:string} */
    public function __construct(
        private string $endpoint,
        private string $accessKey,
        private $http = null,
    ) {}

    public function deliver(string $envelopeFrom, array $recipients, string $raw, array $meta = []): ?string
    {
        if ($this->endpoint === '' || $this->accessKey === '') {
            throw new \RuntimeException('Azure Communication Services is not configured (endpoint or access key missing).');
        }
        if (count($recipients) !== 1) {
            throw new \RuntimeException('Azure Communication Services takes exactly one recipient per message.');
        }
        $input = $meta['input'] ?? null;
        if (!is_array($input)) {
            throw new \RuntimeException('Azure Communication Services needs the message input to build the REST body.');
        }
        $json = json_encode(AcsPayload::fromInput($input), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('The message could not be encoded for Azure Communication Services.');
        }
        if (strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException('The message is larger than the 10 MB Azure limit.');
        }
        $host = (string) parse_url($this->endpoint, PHP_URL_HOST);
        $headers = (new AcsSigner($this->accessKey))->sign('POST', self::PATH, $host, $json);
        $headers['Content-Type'] = 'application/json';
        $headers['Operation-Id'] = (string) ($meta['operation_id'] ?? '');

        $resp = $this->send('POST', $this->endpoint . self::PATH, $headers, $json);
        if ($resp['status'] === 429) {
            throw new \RuntimeException('Azure Communication Services rate limit reached (a new account allows 30 emails a minute and 100 an hour). Try again later.');
        }
        if ($resp['status'] !== 202) {
            throw new \RuntimeException('Azure Communication Services refused the message (HTTP ' . $resp['status'] . '): ' . self::errorSlice($resp['body']));
        }
        $id = is_array($decoded = json_decode($resp['body'], true)) ? ($decoded['id'] ?? null) : null;
        if (is_string($id) && $id !== '' && strlen($id) <= 128 && preg_match('/^[A-Za-z0-9._-]+$/D', $id) === 1) {
            return $id;
        }
        return (string) ($meta['operation_id'] ?? '');
    }

    /** First 200 characters of the provider's error message, if the body carries one. */
    private static function errorSlice(string $body): string
    {
        $decoded = json_decode($body, true);
        $msg = is_array($decoded) && isset($decoded['error']['message']) && is_string($decoded['error']['message']) ? $decoded['error']['message'] : '';
        return substr($msg, 0, 200);
    }

    private function send(string $method, string $url, array $headers, string $body): array
    {
        $http = $this->http ?? self::curl(...);
        return $http($method, $url, $headers, $body);
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private static function curl(string $method, string $url, array $headers, string $body): array
    {
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => array_map(fn($k, $v) => "$k: $v", array_keys($headers), array_values($headers)),
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $out = curl_exec($ch);
        if ($out === false) {
            curl_close($ch);
            throw new \RuntimeException('Could not reach Azure Communication Services.');
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $out];
    }
}
