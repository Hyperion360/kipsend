<?php // app/src/Controllers/EventsController.php
namespace App\Controllers;
use App\Mail\Bounce\LogProcessor;
use App\Provider\{ProviderConfig, ProviderStore, SesEventMapper, SnsVerifier};
use Kip\{Http\Request, Http\Response};
use Kip\Routing\Post;

/**
 * Public endpoint for provider callbacks. It trusts nothing in the request until
 * the Amazon signature and the topic check out. A guest POST with no Origin
 * header passes Kip's same-origin check (see UController), which is what SNS sends.
 * Every failed trust check is the same bare 403; the reason goes to ProviderStore for the admin page.
 */
final class EventsController
{
    private const MAX_BYTES = 262144;
    private const MAX_AGE_SECONDS = 14 * 86400;

    public function __construct(
        private Request $request,
        private ProviderConfig $provider,
        private SnsVerifier $verifier,
        private LogProcessor $processor,
        private ProviderStore $status,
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
        $sent = strtotime((string) ($m['Timestamp'] ?? ''));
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
}
