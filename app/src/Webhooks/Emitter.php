<?php // app/src/Webhooks/Emitter.php
namespace App\Webhooks;
use Kip\Database;

/**
 * Writes events to the outbox. It never opens its own transaction: callers
 * emit inside the transaction that changes the state, so the event is
 * committed or rolled back together with that change. Delivery is the
 * Dispatcher's job and happens later, outside any transaction.
 */
final class Emitter
{
    /** Events an endpoint can subscribe to. webhook.test is sent only by the test button. */
    public const EVENTS = [
        'message.delivered', 'message.deferred', 'message.bounced', 'message.expired',
        'message.complained', 'message.suppressed', 'suppression.added', 'suppression.removed',
        'domain.paused', 'domain.dns_failed',
    ];

    /** @var array<int,string> domain id => name, so a batch looks each domain up once */
    private array $domains = [];

    public function __construct(private Database $db) {}

    /**
     * @param array<string,mixed> $data event fields; the domain name is added when a domain id is given
     * @return array{id:int,public_id:string} the outbox row
     */
    public function emit(string $event, ?int $domainId, ?string $messagePublicId, array $data): array
    {
        $publicId = 'evt_' . bin2hex(random_bytes(12));
        $now = gmdate('Y-m-d H:i:s');
        if ($domainId !== null) $data = ['domain' => $this->domainName($domainId)] + $data;
        $payload = json_encode(
            ['id' => $publicId, 'event' => $event, 'created_at' => str_replace(' ', 'T', $now) . 'Z', 'data' => $data],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        $this->db->query(
            'INSERT INTO webhook_events (public_id, event, domain_id, message_public_id, payload, created_at) VALUES (?,?,?,?,?,?)',
            [$publicId, $event, $domainId, $messagePublicId, $payload, $now]
        );
        return ['id' => (int) $this->db->lastInsertId(), 'public_id' => $publicId];
    }

    /**
     * The shape shared by every message.* event. No subject and no body: the
     * receiver gets the outcome, not the content.
     *
     * @param array<string,mixed> $msg a messages row
     * @param array<string,mixed> $extra
     */
    public function message(string $event, array $msg, array $extra): void
    {
        $this->emit($event, (int) $msg['domain_id'], (string) $msg['public_id'],
            ['message_id' => $msg['public_id'], 'to' => strtolower((string) $msg['to_email'])] + $extra);
    }

    private function domainName(int $id): ?string
    {
        if (!array_key_exists($id, $this->domains)) {
            $this->domains[$id] = $this->db->one('SELECT name FROM domains WHERE id = ?', [$id])['name'] ?? null;
        }
        return $this->domains[$id];
    }
}
