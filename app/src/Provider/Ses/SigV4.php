<?php // app/src/Provider/Ses/SigV4.php
namespace App\Provider\Ses;

/**
 * AWS Signature Version 4 for header authentication. Pure: the clock is passed in.
 * The URL path is signed as given. That is right for every path Kipsend calls,
 * which holds only unreserved characters; a service other than S3 would expect a
 * path with escapes in it to be encoded a second time.
 */
final class SigV4
{
    public function __construct(
        private string $key,
        #[\SensitiveParameter] private string $secret,
        #[\SensitiveParameter] private ?string $token,
    ) {}

    /** @param array<string,string> $headers @return array<string,string> $headers plus the signing headers */
    public function headers(string $method, string $url, array $headers, string $body, string $region, string $service, int $now): array
    {
        $date = gmdate('Ymd\THis\Z', $now);
        $headers['X-Amz-Date'] = $date;
        if ($this->token !== null && $this->token !== '') $headers['X-Amz-Security-Token'] = $this->token;

        $parts = parse_url($url);
        $canonical = [];
        foreach ($headers as $name => $value) $canonical[strtolower($name)] = trim((string) preg_replace('/ +/', ' ', $value));
        $canonical += ['host' => (string) ($parts['host'] ?? '')];
        ksort($canonical, SORT_STRING);
        $signed = implode(';', array_keys($canonical));

        $query = [];
        foreach (explode('&', $parts['query'] ?? '') as $pair) {
            if ($pair === '') continue;
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $query[] = [rawurlencode(rawurldecode($name)), rawurlencode(rawurldecode($value))];
        }
        usort($query, fn(array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $request = $method . "\n" . ($parts['path'] ?? '/') . "\n"
            . implode('&', array_map(fn(array $q) => "$q[0]=$q[1]", $query)) . "\n"
            . implode('', array_map(fn($n, $v) => "$n:$v\n", array_keys($canonical), $canonical)) . "\n"
            . $signed . "\n" . hash('sha256', $body);

        $scope = substr($date, 0, 8) . "/$region/$service/aws4_request";
        $toSign = "AWS4-HMAC-SHA256\n$date\n$scope\n" . hash('sha256', $request);

        $signingKey = 'AWS4' . $this->secret;
        foreach (explode('/', $scope) as $piece) $signingKey = hash_hmac('sha256', $piece, $signingKey, true);

        $headers['Authorization'] = "AWS4-HMAC-SHA256 Credential={$this->key}/$scope,SignedHeaders=$signed,Signature="
            . hash_hmac('sha256', $toSign, $signingKey);
        return $headers;
    }
}
