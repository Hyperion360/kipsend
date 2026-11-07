<?php // tests/fixtures/loopback-router.php: router script for the loopback-only test server (127.0.0.1, never the network)
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$state = json_decode((string) @file_get_contents((string) getenv('LOOPBACK_STATE')), true) ?: [];
$json = static function (int $status, mixed $body): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
};
if ($path === '/token') { $json($state['token_status'] ?? 200, $state['token'] ?? ['access_token' => 'at-1']); return; }
if ($path === '/user') { $json($state['user_status'] ?? 200, $state['user'] ?? ['sub' => 'uid-1', 'email' => 'new@example.net', 'email_verified' => true]); return; }
if ($path === '/echo') {
    $json(200, ['method' => $_SERVER['REQUEST_METHOD'], 'host' => $_SERVER['HTTP_HOST'] ?? null, 'type' => $_SERVER['CONTENT_TYPE'] ?? null,
        'agent' => $_SERVER['HTTP_USER_AGENT'] ?? null, 'sig' => $_SERVER['HTTP_X_KIPSEND_SIGNATURE'] ?? null, 'expect' => $_SERVER['HTTP_EXPECT'] ?? null,
        'body' => file_get_contents('php://input')]);
    return;
}
if ($path === '/redirect') { http_response_code(302); header('Location: http://127.0.0.1:1/never'); echo 'moved'; return; }
if ($path === '/big') { echo str_repeat('x', 300000); return; }
if (preg_match('~^/status/(\d{3})$~', $path, $m)) { http_response_code((int) $m[1]); echo 'status ' . $m[1]; return; }
http_response_code(404);
