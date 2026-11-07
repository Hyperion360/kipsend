<?php // app/src/Controllers/UController.php
namespace App\Controllers;
use App\Mail\{Suppressions, UnsubscribeTokens};
use App\Webhooks\Emitter;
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
        $this->unsubscribe($email, (int) $msg['domain_id']);
        // A browser form posts text/html; a provider posts the one-click body and wants plain text.
        if (str_contains((string) $this->request->header('accept'), 'text/html')) {
            return $this->view->render('u/done', ['title' => 'You Are Unsubscribed', 'email' => $email]);
        }
        return new Response("Unsubscribed.\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * Permanent, and never downgrades a stronger row such as a complaint. The
     * event is written in the same transaction as the suppression and only when
     * the list really changed, so a double POST (a retried one-click call) emits once.
     */
    private function unsubscribe(string $email, int $domainId): void
    {
        \App\Support\Tx::beginWrite($this->db); // reads first, writes later: take the lock up front
        try {
            $before = $this->suppressions->among([$email])[$email] ?? null;
            $this->suppressions->addPermanent($email, 'unsubscribe', 'one_click');
            if ($before === null || $before === 'soft_bounce') {
                $this->events->emit('suppression.added', $domainId, null, ['email' => $email, 'reason' => 'unsubscribe', 'source' => 'one_click', 'detail' => null]);
            }
            $this->db->commit();
        } catch (\Throwable $t) {
            $this->db->rollBack();
            throw $t;
        }
    }

    /** @return array{to_email:string,domain_id:int}|null */
    private function message(string $token): ?array
    {
        $pid = $this->tokens->verify($token);
        if ($pid === null) return null;
        return $this->db->one('SELECT to_email, domain_id FROM messages WHERE public_id = ?', [$pid]);
    }
}
