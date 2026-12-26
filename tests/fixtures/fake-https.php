<?php // tests/fixtures/fake-https.php
// A stand-in HTTPS proxy on 127.0.0.1. It accepts CONNECT, speaks TLS itself with a test certificate and
// answers from canned routes, so nothing is ever forwarded anywhere. See App\Tests\Support\FakeHttps.
// argv: certificate and key in one PEM file, routes (JSON), request log.
[, $pem, $routes, $log] = $argv;

/** @return array{0:string,1:array<string,string>} the first line and the headers, names lowercased */
function head($c): array
{
    $first = rtrim((string) fgets($c));
    $headers = [];
    while (($line = rtrim((string) fgets($c))) !== '') {
        [$name, $value] = explode(':', $line, 2) + [1 => ''];
        $headers[strtolower($name)] = trim($value);
    }
    return [$first, $headers];
}

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $pem]]));
echo stream_socket_get_name($server, false), "\n";

while ($c = @stream_socket_accept($server, 120)) {
    [$connect] = head($c); // CONNECT host:443 HTTP/1.1
    fwrite($c, "HTTP/1.1 200 Connection established\r\n\r\n");
    if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) { fclose($c); continue; }
    [$request, $headers] = head($c);
    if (strcasecmp($headers['expect'] ?? '', '100-continue') === 0) fwrite($c, "HTTP/1.1 100 Continue\r\n\r\n");
    $length = (int) ($headers['content-length'] ?? 0);
    $body = $length > 0 ? (string) stream_get_contents($c, $length) : '';
    [$method, $path] = explode(' ', $request) + [1 => ''];
    $host = explode(':', explode(' ', $connect)[1] ?? '')[0];
    file_put_contents($log, json_encode(compact('method', 'host', 'path', 'headers', 'body')) . "\n", FILE_APPEND);

    // A form post is routed by its Action, anything else by method and path.
    parse_str($body, $form);
    $route = is_string($form['Action'] ?? null) ? $form['Action'] : "$method $path";
    $answer = (json_decode((string) file_get_contents($routes), true)[$route] ?? [])
        + ['status' => 404, 'headers' => [], 'body' => ''];
    fwrite($c, "HTTP/1.1 {$answer['status']} Canned\r\n"
        . implode('', array_map(fn($h) => "$h\r\n", $answer['headers']))
        . 'Content-Length: ' . strlen($answer['body']) . "\r\nConnection: close\r\n\r\n" . $answer['body']);
    fclose($c);
}
