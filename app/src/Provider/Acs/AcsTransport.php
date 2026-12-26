<?php // app/src/Provider/Acs/AcsTransport.php
namespace App\Provider\Acs;

use App\Mail\Transport;
use App\Provider\Https;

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
        return mb_strcut($msg, 0, 200, 'UTF-8');
    }

    private function send(string $method, string $url, array $headers, string $body): array
    {
        $http = $this->http ?? self::curl(...);
        return $http($method, $url, $headers, $body);
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private static function curl(string $method, string $url, array $headers, string $body): array
    {
        $response = Https::request($method, $url, $headers, $body);
        if ($response['status'] === 0) {
            throw new \RuntimeException('Could not reach Azure Communication Services.');
        }
        return $response;
    }
}
