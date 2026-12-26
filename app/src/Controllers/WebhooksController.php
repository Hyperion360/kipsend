<?php // app/src/Controllers/WebhooksController.php
namespace App\Controllers;
use App\Dashboard\Page;
use App\Webhooks\{Emitter, Registry, Screen, UrlGuard};
use Kip\{Database, Http\Request, Http\Response};
use Kip\Routing\{Auth, Post};

/** Outgoing webhooks: list, create (secret shown once), rotate the secret, switch on or off, delete, test, redeliver. Admins only. */
#[Auth]
final class WebhooksController
{
    public function __construct(private Page $page, private Screen $screen, private Registry $registry, private UrlGuard $guard, private Database $db, private Request $request) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        return $this->page->render('webhooks/index', 'webhooks', 'Webhooks', $this->screen->index() + ['allEvents' => Emitter::EVENTS]);
    }

    public function show(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $found = $this->screen->show((int) $id);
        if ($found === null) return $this->missing();
        return $this->page->render('webhooks/show', 'webhooks', 'Webhook Detail', $found);
    }

    #[Post]
    public function create(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $url = trim($this->request->postStr('url'));
        $picked = $this->request->post['events'] ?? [];
        $events = is_array($picked) ? array_values(array_intersect(Emitter::EVENTS, array_filter($picked, 'is_string'))) : [];
        if ($events === []) return $this->page->back('/webhooks', 'error', 'Pick at least one event to send.');
        $check = $this->guard->check($url);
        if ($check['error'] !== null) return $this->page->back('/webhooks', 'error', $check['error']);
        $domain = null;
        $domainId = $this->request->postStr('domain_id');
        if ($domainId !== '') {
            $domain = $this->db->one('SELECT id, name FROM domains WHERE id = ?', [(int) $domainId]);
            if ($domain === null) return $this->page->back('/webhooks', 'error', 'That domain no longer exists.');
        }
        $made = $this->registry->create($url, $events, $domain === null ? null : (int) $domain['id']);
        // Rendered straight from this POST, like a new API key: the secret is not in a URL or the session.
        $html = $this->page->render('webhooks/created', 'webhooks', 'New Webhook', [
            'id' => $made['id'], 'secret' => $made['secret'], 'url' => $url, 'events' => $events, 'domain' => $domain['name'] ?? null,
        ]);
        return new Response($html, 200, ['Cache-Control' => 'no-store']);
    }

    #[Post]
    public function rotate(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        // Read first: once the secret changes, nothing that can fail should stand between it and the screen.
        $row = $this->db->one('SELECT w.url, w.events, d.name AS domain FROM webhooks w LEFT JOIN domains d ON d.id = w.domain_id WHERE w.id = ?', [(int) $id]);
        $secret = $row === null ? null : $this->registry->rotate((int) $id);
        if ($secret === null) return $this->missing();
        $html = $this->page->render('webhooks/created', 'webhooks', 'New Signing Secret', [
            'id' => (int) $id, 'secret' => $secret, 'url' => $row['url'],
            'events' => explode(',', $row['events']), 'domain' => $row['domain'], 'rotated' => true,
        ]);
        return new Response($html, 200, ['Cache-Control' => 'no-store']);
    }

    #[Post]
    public function enable(string $id = ''): mixed
    {
        return $this->toggle((int) $id, true);
    }

    #[Post]
    public function disable(string $id = ''): mixed
    {
        return $this->toggle((int) $id, false);
    }

    #[Post]
    public function delete(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $this->registry->delete((int) $id);
        return $this->page->back('/webhooks', 'ok', 'The webhook was deleted. Nothing more will be sent to it.');
    }

    #[Post]
    public function test(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        if (!$this->registry->sendTest((int) $id)) return $this->missing();
        return $this->page->back('/webhooks/show/' . (int) $id, 'ok', 'A test event is queued. It is sent within a few seconds; reload to see the result.');
    }

    #[Post]
    public function redeliver(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $hook = $this->registry->redeliver((int) $id);
        if ($hook === null) return $this->missing();
        return $this->page->back('/webhooks/show/' . $hook, 'ok', 'The event is queued to be sent again. Reload in a few seconds to see the result.');
    }

    private function toggle(int $id, bool $on): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        if (!$this->registry->setActive($id, $on)) return $this->missing();
        return $this->page->back('/webhooks', 'ok', $on ? 'The webhook is on.' : 'The webhook is off. Events that happen while it is off are not sent to it later.');
    }

    private function missing(): Response
    {
        return new Response($this->page->render('dashboard/missing', 'webhooks', 'Webhook Not Found', ['what' => 'webhook', 'back' => '/webhooks']), 404);
    }
}
