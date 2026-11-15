<?php // app/src/Controllers/MessagesController.php
namespace App\Controllers;
use App\Dashboard\{MessageList, Page};
use App\Mail\Retry;
use Kip\Http\{Request, Response};
use Kip\Routing\{Auth, Post};

/** Message list with filters, and one message with its delivery events. Admins only. */
#[Auth]
final class MessagesController
{
    public function __construct(private Page $page, private MessageList $messages, private Request $request, private Retry $retry,
        private \App\Provider\ProviderConfig $provider = new \App\Provider\ProviderConfig()) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $status = $this->request->str('status');
        $f = [
            'status' => in_array($status, MessageList::STATUSES, true) ? $status : '',
            'recipient' => mb_substr($this->request->str('recipient'), 0, 254),
            'domain' => mb_substr($this->request->str('domain'), 0, 253),
            'from' => $this->date($this->request->str('from')),
            'until' => $this->date($this->request->str('until')),
        ];
        $page = max(1, min(10000, (int) $this->request->str('page')));
        $result = $this->messages->page($f, $page);
        // Links that keep the filters and change only the page.
        $keep = array_filter($f, fn ($v) => $v !== '');
        return $this->page->render('messages/index', 'messages', 'Messages', [
            'f' => $f, 'rows' => $result['rows'], 'domains' => $result['domains'], 'more' => $result['more'],
            'page' => $page, 'statuses' => MessageList::STATUSES,
            'newer' => $page > 1 ? '/messages?' . http_build_query($keep + ['page' => $page - 1]) : null,
            'older' => $result['more'] ? '/messages?' . http_build_query($keep + ['page' => $page + 1]) : null,
            'filtered' => $keep !== [],
        ]);
    }

    public function show(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $found = $this->messages->find($id);
        if ($found === null) {
            return new Response($this->page->render('dashboard/missing', 'messages', 'Message Not Found', ['what' => 'message', 'back' => '/messages']), 404);
        }
        // In acs mode nothing can be retried through local Postfix, so the screen says so
        // instead of offering a working button.
        $retryBlocker = $this->provider->name === 'acs' ? Retry::ACS_RETRY_BLOCKER : Retry::blocker($found['message'], $found['events']);
        return $this->page->render('messages/show', 'messages', 'Message Detail', $found + ['retryBlocker' => $retryBlocker]);
    }

    /** Hands a failed message's stored copy back to the mail server for the same recipient. */
    #[Post]
    public function retry(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $back = '/messages/show/' . rawurlencode($id);
        if ($this->messages->find($id) === null) return $this->page->back('/messages', 'error', 'That message no longer exists.');
        $r = $this->retry->retry($id);
        return $this->page->back($back, $r['ok'] ? 'ok' : 'error', $r['message']);
    }

    /** A YYYY-MM-DD string or ''. Anything else is dropped rather than guessed at. */
    private function date(string $s): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        return $d !== false && $d->format('Y-m-d') === $s ? $s : '';
    }
}
