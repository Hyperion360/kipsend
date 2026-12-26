<?php // app/src/Dashboard/Page.php
namespace App\Dashboard;
use Kip\{Http\Response, Session, View};

/** What every dashboard controller shares: the admin gate, the layout data and one-shot notices. */
final class Page
{
    private const FLASH = 'ks_flash';

    public function __construct(private View $view, private Session $session, private Gate $gate) {}

    /** A 403 for a logged-in user who is not an admin, null when the request may go on. */
    public function guard(): ?Response
    {
        if ($this->gate->isAdmin()) return null;
        return new Response($this->view->render('dashboard/forbidden', [
            'title' => 'Not Allowed', 'loggedIn' => true, 'isAdmin' => false, 'csrf' => $this->session->csrfToken(),
        ]), 403);
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, string $current, string $title, array $data = []): string
    {
        $flash = $this->session->get(self::FLASH);
        if ($flash !== null) $this->session->forget(self::FLASH);
        return $this->view->render($template, $data + [
            'title' => $title, 'current' => $current, 'wide' => true, 'loggedIn' => true, 'isAdmin' => true,
            'csrf' => $this->session->csrfToken(), 'flash' => is_array($flash) ? $flash : null,
        ]);
    }

    /** A page that shows a secret once: the browser is told not to keep a copy. */
    public static function secret(string $html): Response
    {
        return new Response($html, 200, ['Cache-Control' => 'no-store']);
    }

    /** The 404 for an ID that is not there. $what is the singular of the section: domain, message, webhook. */
    public function missing(string $what): Response
    {
        return new Response($this->render('dashboard/missing', $what . 's', ucfirst($what) . ' Not Found', ['what' => $what, 'back' => '/' . $what . 's']), 404);
    }

    /** Shown once on the next page, then gone. Never carried in a URL. */
    private function flash(string $kind, string $text): void
    {
        $this->session->set(self::FLASH, ['kind' => $kind, 'text' => $text]);
    }

    public function back(string $path, string $kind, string $text): Response
    {
        $this->flash($kind, $text);
        return Response::redirect($path);
    }
}
