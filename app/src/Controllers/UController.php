<?php // app/src/Controllers/UController.php
namespace App\Controllers;
use App\Mail\{Suppressions, UnsubscribeTokens};
use Kip\{Database, Http\Request, Http\Response, View};
use Kip\Routing\{Get, Post};

/**
 * /u/{token} (rewritten to /u/go/{token}, see UnsubscribeTokens::routeUri): the unsubscribe link in List-Unsubscribe. GET only shows a
 * confirmation form, because mail scanners prefetch links and must never
 * unsubscribe anyone. POST does the work, for both the one-click call a mail
 * provider makes server to server and the browser form.
 */
final class UController
{
    public function __construct(
        private Request $request,
        private View $view,
        private Database $db,
        private UnsubscribeTokens $tokens,
        private Suppressions $suppressions,
    ) {}

    #[Get] #[Post]
    public function go(string $token): Response|string
    {
        $email = $this->recipient($token);
        // One answer for a bad signature and an unknown message, so a probe learns nothing.
        if ($email === null) return new Response('Page not found', 404);

        if ($this->request->method !== 'POST') {
            return $this->view->render('u/confirm', ['title' => 'Confirm Unsubscribe', 'email' => $email]);
        }
        // Permanent, and never downgrades a stronger row such as a complaint. Repeats are harmless.
        $this->suppressions->addPermanent($email, 'unsubscribe', 'one_click');
        // A browser form posts text/html; a provider posts the one-click body and wants plain text.
        if (str_contains((string) $this->request->header('accept'), 'text/html')) {
            return $this->view->render('u/done', ['title' => 'You Are Unsubscribed', 'email' => $email]);
        }
        return new Response("Unsubscribed.\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function recipient(string $token): ?string
    {
        $pid = $this->tokens->verify($token);
        if ($pid === null) return null;
        return $this->db->one('SELECT to_email FROM messages WHERE public_id = ?', [$pid])['to_email'] ?? null;
    }
}
