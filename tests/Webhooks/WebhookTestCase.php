<?php // tests/Webhooks/WebhookTestCase.php
namespace App\Tests\Webhooks;
use App\Tests\Dashboard\DashboardTestCase;
use App\Webhooks\{Dispatcher, Emitter, Registry, UrlGuard};

/**
 * Shared fixture: a fake resolver, a fake HTTP client that records every
 * request and answers from a queue, and a dispatcher wired to both. Nothing
 * here touches the network.
 */
abstract class WebhookTestCase extends DashboardTestCase
{
    /** @var array<string,list<string>> host => addresses; tests edit it to simulate DNS changes */
    protected array $dns = [];
    /** @var list<array{url:string,headers:list<string>,body:string,ip:?string,timeout:int}> */
    protected array $sent = [];
    /** @var list<array{status:int,body:string,error:?string}> answers consumed in order; empty means 200 OK */
    protected array $answers = [];
    protected UrlGuard $guard;
    protected Dispatcher $dispatcher;
    protected Emitter $emitter;
    protected Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dns = ['hooks.example.org' => ['93.184.216.34'], 'internal.example.org' => ['10.0.0.5']];
        $this->guard = new UrlGuard($this->app, fn (string $host): array => $this->dns[$host] ?? []);
        $this->app->container->instance(UrlGuard::class, $this->guard);
        $this->dispatcher = new Dispatcher($this->db, $this->guard, function (string $url, array $headers, string $body, ?string $ip, int $timeout): array {
            $this->sent[] = compact('url', 'headers', 'body', 'ip', 'timeout');
            return array_shift($this->answers) ?? ['status' => 200, 'body' => 'ok', 'error' => null];
        });
        $this->app->container->instance(Dispatcher::class, $this->dispatcher);
        $this->emitter = new Emitter($this->db);
        $this->registry = new Registry($this->db, $this->emitter, $this->dispatcher);
    }

    /** @param list<string> $events @return array{id:int,secret:string} */
    protected function hook(array $events = ['message.delivered'], ?int $domain = null, string $url = 'https://hooks.example.org/in'): array
    {
        return $this->registry->create($url, $events, $domain);
    }

    protected function emitDelivered(string $pid = 'msg_000000000000000000000001', int $domain = 1): void
    {
        $this->emitter->emit('message.delivered', $domain, $pid, ['message_id' => $pid, 'to' => 'a@dest.test']);
    }

    protected function header(array $request, string $name): ?string
    {
        foreach ($request['headers'] as $line) {
            if (stripos($line, "$name: ") === 0) return substr($line, strlen($name) + 2);
        }
        return null;
    }

    /** @return list<array<string,mixed>> */
    protected function deliveries(): array
    {
        return $this->db->all('SELECT * FROM webhook_deliveries ORDER BY id');
    }

    protected function rowCount(string $table): int
    {
        return (int) $this->db->one("SELECT COUNT(*) AS n FROM $table")['n'];
    }
}
