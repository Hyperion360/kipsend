<?php // app/src/Controllers/MessagesController.php
namespace App\Controllers;
use App\Dashboard\{MessageList, Page};
use Kip\Http\{Request, Response};
use Kip\Routing\Auth;

/** Message list with filters, and one message with its delivery events. Admins only. */
#[Auth]
final class MessagesController
{
    public function __construct(private Page $page, private MessageList $messages, private Request $request) {}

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
        return $this->page->render('messages/show', 'messages', 'Message Detail', $found);
    }

    /** A YYYY-MM-DD string or ''. Anything else is dropped rather than guessed at. */
    private function date(string $s): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        return $d !== false && $d->format('Y-m-d') === $s ? $s : '';
    }
}
