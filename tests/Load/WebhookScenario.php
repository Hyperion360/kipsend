<?php // tests/Load/WebhookScenario.php
namespace App\Tests\Load;

use App\Webhooks\{Dispatcher, HttpClient, UrlGuard};
use Kip\Database;

/**
 * Outgoing webhook rate. The shipped guard refuses loopback and plain http, so the real
 * delivery path cannot reach a local listener. The tests get around that with a fake
 * resolver and a fake client; this does the same, but the client forwards to a real
 * listener through the shipped HttpClient, so the HTTP round trip is real.
 */
final class WebhookScenario
{
    public function __construct(private string $root, private string $php, private bool $quick, private int $port = 8100) {}

    /** @return array<string,mixed> */
    private function cell(string $label, int $events, int $hooks, ?int $delayMs, int $workers = 4): array
    {
        $env = new Env($this->root, $this->php, 'hooks');
        try {
            $db = $env->boot();
            $pdo = Seed::open($env->dir);
            for ($h = 1; $h <= $hooks; $h++) $pdo->exec("INSERT INTO webhooks (url, secret, events, domain_id, active, since_event_id, created_at) VALUES ('https://hooks$h.load.test/in','whsec_$h','message.delivered',NULL,1,0,'2026-01-01 00:00:00')");
            $e = $pdo->prepare('INSERT INTO webhook_events (public_id, event, domain_id, message_public_id, payload, fanned_out_at, created_at) VALUES (?,?,?,?,?,NULL,?)');
            $pdo->beginTransaction();
            for ($i = 0; $i < $events; $i++) $e->execute([sprintf('evt_%024x', $i), 'message.delivered', 1, Seed::pid($i), json_encode(['id' => "evt_$i", 'event' => 'message.delivered', 'data' => ['message_id' => Seed::pid($i), 'to' => Seed::rcpt($i), 'status' => 'delivered', 'dsn' => '2.0.0']]), gmdate('Y-m-d H:i:s')]);
            $pdo->commit();
            unset($pdo);
            $guard = new UrlGuard($env->app, fn (string $host): array => ['93.184.216.34']);   // a public-looking answer, as the tests do
            $real = $delayMs !== null;
            $sent = 0;
            if ($real) {
                $env->serve($this->port, $workers, [], 'tests/Load', [], $this->root . '/tests/Load/hook-receiver.php');
                $http = new HttpClient();
                $target = "http://127.0.0.1:{$this->port}/hook?delay=$delayMs";
                $client = function (string $url, array $headers, string $body, ?string $ip, int $timeout) use ($http, $target, &$sent): array { $sent++; return $http($target, $headers, $body, null, $timeout); };
            } else {
                $client = function () use (&$sent): array { $sent++; return ['status' => 200, 'body' => 'ok', 'error' => null]; };
            }
            $d = new Dispatcher($db, $guard, $client);
            $t = microtime(true);
            $fan = 0;
            while (($n = $d->fanOut()) > 0) $fan += $n;
            $tFan = microtime(true) - $t;
            $t = microtime(true);
            $done = 0;
            while (($n = $d->deliverDue()) > 0) $done += $n;
            $tDel = microtime(true) - $t;
            $pdo = Seed::open($env->dir);
            $states = $pdo->query('SELECT state, COUNT(*) FROM webhook_deliveries GROUP BY state')->fetchAll(\PDO::FETCH_KEY_PAIR);
            return ['label' => $label, 'events' => $events, 'hooks' => $hooks, 'fan_s' => $tFan, 'fan_eps' => $fan / max($tFan, 1e-9), 'del' => $done, 'del_s' => $tDel, 'dps' => $done / max($tDel, 1e-9), 'states' => $states];
        } finally { $env->cleanup(); }
    }

    /** @return array{text:string,rows:list<array<string,mixed>>} */
    public function run(): array
    {
        $n = $this->quick ? 200 : 3000;
        $rows = [];
        foreach ([
            ['no HTTP (stub client), 1 webhook', $n, 1, null],
            ['local listener, 1 webhook', $n, 1, 0],
            ['local listener, 5 webhooks per event', intdiv($n, 5), 5, 0],
            ['local listener answering after 50 ms', intdiv($n, 6), 1, 50],
        ] as [$l, $e, $h, $dl]) {
            $r = $this->cell($l, $e, $h, $dl);
            fwrite(STDERR, sprintf("  %-42s %7.1f deliveries/s\n", $l, $r['dps']));
            $rows[] = $r;
        }
        $t = array_map(fn ($r) => [$r['label'], $r['events'], $r['hooks'], $r['fan_eps'], $r['del'], $r['del_s'], $r['dps'], json_encode($r['states'])], $rows);
        $text = Stats::table(['case', 'events', 'webhooks', 'fan-out events/s', 'deliveries', 'seconds', 'deliveries/s', 'states'], $t);
        $text .= "\nStock guard check: UrlGuard refuses 127.0.0.1 (private or reserved) and plain http unless kipsend.webhooks_allow_http is set, so the shipped path cannot call a local listener. Existing tests use a fake resolver and a fake client; these runs do the same, with the client forwarding to a real listener.\n";
        return ['text' => $text, 'rows' => $rows];
    }
}
