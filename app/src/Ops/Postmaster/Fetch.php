<?php // app/src/Ops/Postmaster/Fetch.php
namespace App\Ops\Postmaster;

/**
 * A small HTTP client for the reputation pulls, used as a callable:
 * (method, url, header lines, body or null, timeout seconds) to
 * ['status' => int, 'body' => string, 'error' => ?string].
 *
 * The hosts are fixed in code (Google's API and token host, Microsoft's SNDS
 * host), never taken from a user, so the SSRF guard the webhooks need does not
 * apply here. Redirects are not followed and TLS is always verified.
 */
final class Fetch
{
    private const MAX_BODY = 2_000_000;

    /** @param list<string> $headers */
    public function __invoke(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '',
            'follow_location' => 0, 'max_redirects' => 0, 'timeout' => $timeout, 'ignore_errors' => true,
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $text = @file_get_contents($url, false, $ctx, 0, self::MAX_BODY);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) $status = (int) $m[1];
        }
        if ($text === false && $status === 0) {
            // The URL can carry a key, so the reason is generic rather than the stream's own message.
            return ['status' => 0, 'body' => '', 'error' => 'The request failed or timed out.'];
        }
        return ['status' => $status, 'body' => (string) $text, 'error' => null];
    }
}
