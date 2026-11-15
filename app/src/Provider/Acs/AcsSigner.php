<?php // app/src/Provider/Acs/AcsSigner.php
namespace App\Provider\Acs;

/** Signs one ACS REST request (HMAC-SHA256 with the resource access key). The key lives only here. */
final class AcsSigner
{
    public function __construct(private string $accessKeyBase64) {}

    /** @return array<string,string> headers to add to the request, including host-independent Authorization */
    public function sign(string $method, string $pathAndQuery, string $host, string $body, ?int $now = null): array
    {
        $key = base64_decode($this->accessKeyBase64, true);
        if ($key === false || $key === '') {
            throw new \InvalidArgumentException('The ACS access key is missing or not valid base64.');
        }
        $date = gmdate('D, d M Y H:i:s', $now ?? time()) . ' GMT';
        $hash = base64_encode(hash('sha256', $body, true));
        $toSign = strtoupper($method) . "\n" . $pathAndQuery . "\n" . $date . ';' . $host . ';' . $hash;
        $sig = base64_encode(hash_hmac('sha256', $toSign, $key, true));
        return [
            'x-ms-date' => $date,
            'x-ms-content-sha256' => $hash,
            'Authorization' => 'HMAC-SHA256 SignedHeaders=x-ms-date;host;x-ms-content-sha256&Signature=' . $sig,
        ];
    }
}
