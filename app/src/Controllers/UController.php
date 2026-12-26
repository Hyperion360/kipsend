<?php // app/src/Controllers/UController.php
namespace App\Controllers;
use App\Mail\{Suppressions, UnsubscribeLinks, UnsubscribeTokens};
use App\Webhooks\Emitter;
use Kip\{Http\Request, Http\Response, View};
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
        private UnsubscribeTokens $tokens,
        private UnsubscribeLinks $links,
        private Suppressions $suppressions,
        private Emitter $events,
    ) {}

    #[Get] #[Post]
    public function go(string $token): Response|string
    {
        $msg = $this->message($token);
        // One answer for a bad signature and an unknown message, so a probe learns nothing.
        if ($msg === null) return new Response('Page not found', 404);
        $email = (string) $msg['to_email'];

        if ($this->request->method !== 'POST') {
            return $this->view->render('u/confirm', ['title' => 'Confirm Unsubscribe', 'email' => $email]);
        }
        $this->suppressions->unsubscribe($email, (int) $msg['domain_id'], 'one_click', $this->events);
        // A browser form posts text/html; a provider posts the one-click body and wants plain text.
        if (str_contains((string) $this->request->header('accept'), 'text/html')) {
            return $this->view->render('u/done', ['title' => 'You Are Unsubscribed', 'email' => $email]);
        }
        return new Response("Unsubscribed.\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** @return array{to_email:string,domain_id:int}|null */
    private function message(string $token): ?array
    {
        $pid = $this->tokens->verify($token);
        if ($pid === null) return null;
        return $this->links->find($pid);
    }
}
