<?php // app/src/Webhooks/HttpClient.php
namespace App\Webhooks;

/**
 * The real HTTP client, used as a callable by the Dispatcher:
 * (url, header lines, body, pinned ip, timeout seconds) to
 * ['status' => int, 'body' => string, 'error' => ?string]. It POSTs, never
 * follows a redirect, and connects to the pinned address while keeping the
 * host name for TLS, so the address the guard approved is the one used.
 * curl is preferred; plain streams are the fallback when it is not loaded.
 */
final class HttpClient
{
    private const MAX_BODY = 65536; // enough to show an excerpt; the rest is not read

    /** @param list<string> $headers */
    public function __invoke(string $url, array $headers, string $body, ?string $ip, int $timeout): array
    {
        return extension_loaded('curl') ? $this->curl($url, $headers, $body, $ip, $timeout) : $this->stream($url, $headers, $body, $ip, $timeout);
    }

    /** @param list<string> $headers */
    private function curl(string $url, array $headers, string $body, ?string $ip, int $timeout): array
    {
        $p = parse_url($url);
        $host = strtolower(trim($p['host'] ?? '', '[]'));
        $port = $p['port'] ?? (strtolower($p['scheme'] ?? '') === 'https' ? 443 : 80);
        $got = '';
        $capped = false;
        $ch = curl_init($url);
        $opts = [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => 'Kipsend-Webhooks/1',
            CURLOPT_WRITEFUNCTION => function ($c, string $data) use (&$got, &$capped): int {
                $got .= substr($data, 0, max(0, self::MAX_BODY - strlen($got)));
                if (strlen($got) >= self::MAX_BODY) { $capped = true; return 0; } // stop reading a huge reply
                return strlen($data);
            },
        ];
        if ($ip !== null && filter_var($host, FILTER_VALIDATE_IP) === false) {
            $opts[CURLOPT_RESOLVE] = ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)];
        }
        curl_setopt_array($ch, $opts);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $errno === 0 || $capped ? null : ($errno === CURLE_OPERATION_TIMEDOUT ? "Timed out after {$timeout}s." : curl_error($ch));
        curl_close($ch);
        return ['status' => $status, 'body' => $got, 'error' => $error];
    }

    /** @param list<string> $headers */
    private function stream(string $url, array $headers, string $body, ?string $ip, int $timeout): array
    {
        $p = parse_url($url);
        $host = $p['host'] ?? '';
        $target = $url;
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => trim($host, '[]'), 'SNI_enabled' => true];
        if ($ip !== null && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
            // Connect to the approved address, but keep the real name in Host and TLS.
            $target = ($p['scheme'] ?? 'https') . '://' . (str_contains($ip, ':') ? "[$ip]" : $ip)
                . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
            $headers[] = 'Host: ' . $host . (isset($p['port']) ? ':' . $p['port'] : '');
        }
        $ctx = stream_context_create(['http' => [
            'method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body,
            'follow_location' => 0, 'max_redirects' => 0, 'timeout' => $timeout, 'ignore_errors' => true,
        ], 'ssl' => $ssl]);
        $text = @file_get_contents($target, false, $ctx, 0, self::MAX_BODY);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) $status = (int) $m[1];
        }
        if ($text === false && $status === 0) {
            $last = error_get_last()['message'] ?? 'The request failed.';
            return ['status' => 0, 'body' => '', 'error' => str_contains($last, 'timed out') ? "Timed out after {$timeout}s." : $last];
        }
        return ['status' => $status, 'body' => (string) $text, 'error' => null];
    }
}
