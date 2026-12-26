<?php // app/src/Controllers/EventsController.php
namespace App\Controllers;
use App\Mail\Bounce\LogProcessor;
use App\Provider\Acs\AcsEventMapper;
use App\Provider\{ProviderConfig, ProviderStore, SesEventMapper, SnsVerifier};
use Kip\{Database, Http\Request, Http\Response};
use Kip\Routing\Post;

/**
 * Public endpoint for provider callbacks. It trusts nothing in the request until
 * the Amazon signature (SES) or the shared secret (ACS) checks out. A guest POST
 * with no Origin header passes Kip's same-origin check (see UController), which
 * is what SNS and Event Grid send. Every failed trust check is the same bare
 * 403; the reason goes to ProviderStore for the admin page.
 */
final class EventsController
{
    private const MAX_BYTES = 262144;
    private const MAX_AGE_SECONDS = 14 * 86400;
    private const MAX_EVENTS = 100;
    /** An unknown message younger than this earns a 503, so Event Grid retries after the link lands. */
    private const RETRY_HINT_SECONDS = 600;

    public function __construct(
        private Request $request,
        private ProviderConfig $provider,
        private SnsVerifier $verifier,
        private LogProcessor $processor,
        private ProviderStore $status,
        private Database $db,
    ) {}

    #[Post]
    public function ses(): Response
    {
        if ($this->provider->name !== 'ses') return new Response('Page not found', 404);
        $body = $this->request->body;
        if (strlen($body) > self::MAX_BYTES) return new Response('Too large', 413);
        $m = json_decode($body, true);
        if (!is_array($m)) return new Response('Bad request', 400);

        // A genuine but old signed message must not be replayed after retention has purged its rows (14 days).
        // Only the start: strtotime takes many seconds on a long run of signs, and this runs before the signature check.
        $sent = strtotime(substr((string) ($m['Timestamp'] ?? ''), 0, 200));
        // Until the signature verifies, anyone can send this, so nothing here may be written to provider_status.
        if ($sent === false || $sent < time() - self::MAX_AGE_SECONDS) return new Response('Forbidden', 403);
        if (!$this->verifier->verify($m)) return new Response('Forbidden', 403);
        if (($m['TopicArn'] ?? null) !== $this->provider->topicArn) {
            // Signed by Amazon, so this is a real misconfiguration worth showing the admin.
            $this->status->record('last_error', 'Message came from a different SNS topic than KIPSEND_SES_TOPIC_ARN. Check the topic ARN and region.');
            return new Response('Forbidden', 403);
        }

        switch ($m['Type'] ?? null) {
            case 'SubscriptionConfirmation':
                $url = (string) ($m['SubscribeURL'] ?? '');
                if (!SnsVerifier::trustedHost($url)) {
                    $this->status->record('last_error', 'SubscribeURL was not an Amazon SNS address, so it was not opened.');
                    return new Response('ok', 200);
                }
                $this->status->record('subscription', $this->status->fetch($url) !== null ? 'confirmed' : 'confirm_failed');
                return new Response('ok', 200);
            case 'Notification':
                $event = json_decode((string) $m['Message'], true);
                if (!is_array($event)) {
                    $this->status->record('last_error', 'An SNS message arrived whose body was not an SES event. Is the topic shared with something else?');
                    return new Response('ok', 200);
                }
                $events = SesEventMapper::map($event);
                if ($events !== []) $this->processor->process($events);
                $this->status->record('last_event_at', gmdate('Y-m-d H:i:s'));
                return new Response('ok', 200);
            default:
                return new Response('ok', 200);
        }
    }

    /**
     * Event Grid delivery reports for Azure Communication Services. The order of the
     * checks is deliberate: the handshake is answered before the secret check because
     * Azure's validation call may not carry our custom delivery header;
     * every write still needs the secret.
     */
    #[Post]
    public function acs(): Response
    {
        if ($this->provider->name !== 'acs') return new Response('Page not found', 404);
        $body = $this->request->body;
        if (strlen($body) > self::MAX_BYTES) return new Response('Too large', 413);
        $events = json_decode($body, true);
        if (!is_array($events) || !array_is_list($events)) return new Response('Bad request', 400);
        if (count($events) > self::MAX_EVENTS) return new Response('Bad request', 400);

        // The validation handshake is answered in this response body and nothing else:
        // the validation URL in the event is never fetched.
        if (strcasecmp((string) $this->request->header('aeg-event-type'), 'SubscriptionValidation') === 0) {
            $first = $events[0] ?? null;
            $code = is_array($first) && is_array($first['data'] ?? null) ? ($first['data']['validationCode'] ?? null) : null;
            if (!is_string($code) || preg_match('/^[A-Za-z0-9-]{1,100}$/D', $code) !== 1) return new Response('Bad request', 400);
            return self::json(['validationResponse' => $code], 200);
        }

        // From here on the request claims to carry reports, so every write sits behind the
        // shared secret. A null or empty configured secret refuses everything before any
        // comparison (hash_equals would throw on null), and so does a wrong key.
        $secret = $this->provider->acsEventsSecret;
        if (!is_string($secret) || $secret === '') return new Response('Forbidden', 403);
        if (!hash_equals($secret, (string) $this->request->header('x-kipsend-events-key'))) return new Response('Forbidden', 403);

        $mapped = [];
        $ages = [];
        foreach ($events as $e) {
            if (!is_array($e)) continue;
            // A report older than retention cannot match any surviving row; skip it and answer 200.
            // The live payload spells it deliveryAttemptTimestamp; the capital-S form is kept for safety.
            $tsRaw = $e['data']['deliveryAttemptTimestamp'] ?? $e['data']['deliveryAttemptTimeStamp'] ?? null;
            $ts = is_string($tsRaw) ? strtotime($tsRaw) : false;
            if ($ts !== false && $ts < time() - self::MAX_AGE_SECONDS) continue;
            foreach (AcsEventMapper::map($e) as $m2) {
                $mapped[] = $m2;
                // Same clamp the mapper applies: a future attempt time counts as now, so the
                // retry hint below cannot hold a 503 open on an impossible date.
                $ages[$m2['qid']] = $ts !== false && $ts <= time() ? $ts : time();
            }
        }
        if ($mapped !== []) $this->processor->process($mapped);
        $this->status->record('last_event_at', gmdate('Y-m-d H:i:s'));

        // process() counts unlinked reports but not which ones: one indexed SELECT answers
        // it. A recent report for a message kipsend has not linked yet returns 503 so Event
        // Grid retries; an old one is accepted with 200 (its row is gone or was never ours).
        $missing = $this->unlinked(array_keys($ages));
        foreach ($missing as $qid) {
            if ($ages[$qid] >= time() - self::RETRY_HINT_SECONDS) return new Response('Retry later', 503);
        }
        return new Response('ok', 200);
    }

    /** Which of the given queue ids have no queue_links row. One SELECT per 400 ids. */
    private function unlinked(array $qids): array
    {
        if ($qids === []) return [];
        $found = [];
        foreach (array_chunk($qids, 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->all("SELECT queue_id FROM queue_links WHERE queue_id IN ($in)", $chunk) as $row) {
                $found[$row['queue_id']] = true;
            }
        }
        return array_values(array_filter($qids, fn($q) => !isset($found[$q])));
    }

    private static function json(mixed $data, int $status): Response
    {
        return new Response(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $status, ['Content-Type' => 'application/json']);
    }
}
