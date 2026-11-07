<?php // tests/Load/hook-receiver.php
// A webhook endpoint for the load test: reads the body, waits ?delay=<ms> if asked, answers 200.
file_get_contents('php://input');
$ms = (int) ($_GET['delay'] ?? 0);
if ($ms > 0) usleep(min($ms, 2000) * 1000);
http_response_code(200);
echo 'ok';
