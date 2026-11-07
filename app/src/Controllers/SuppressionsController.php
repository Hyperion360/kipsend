<?php // app/src/Controllers/SuppressionsController.php
namespace App\Controllers;
use App\Dashboard\{Page, SuppressionList};
use App\Mail\Suppressions;
use App\Webhooks\Emitter;
use Kip\Database;
use Kip\Http\{Request, Response};
use Kip\Routing\{Auth, Post};

/** The do-not-send list: search, add, remove, CSV export and import. Admins only. */
#[Auth]
final class SuppressionsController
{
    public function __construct(private Page $page, private SuppressionList $list, private Suppressions $suppressions, private Request $request, private Emitter $events, private Database $db) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $q = mb_substr($this->request->str('q'), 0, 254);
        $page = max(1, min(10000, (int) $this->request->str('page')));
        $r = $this->list->page($q, $page);
        $keep = $q === '' ? [] : ['q' => $q];
        return $this->page->render('suppressions/index', 'suppressions', 'Suppressions', [
            'q' => $q, 'rows' => $r['rows'], 'now' => gmdate('Y-m-d H:i:s'),
            'newer' => $page > 1 ? '/suppressions?' . http_build_query($keep + ['page' => $page - 1]) : null,
            'older' => $r['more'] ? '/suppressions?' . http_build_query($keep + ['page' => $page + 1]) : null,
            'maxImportKb' => intdiv(SuppressionList::MAX_IMPORT_BYTES, 1000),
        ]);
    }

    #[Post]
    public function add(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $email = strtolower($this->request->postStr('email'));
        if (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->page->back('/suppressions', 'error', 'That is not a valid email address, so nothing was added.');
        }
        $note = mb_substr($this->request->postStr('note'), 0, 500);
        $this->suppressions->addPermanent($email, 'manual', 'dashboard', null, $note === '' ? null : $note);
        return $this->page->back('/suppressions', 'ok', "$email will no longer receive mail from this server.");
    }

    #[Post]
    public function remove(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $email = strtolower($this->request->postStr('email'));
        // The webhook event commits with the delete, and only when there was something to remove.
        \App\Support\Tx::beginWrite($this->db); // reads first, writes later: take the lock up front
        try {
            $was = $this->suppressions->among([$email])[$email] ?? null;
            $this->suppressions->remove($email);
            if ($was !== null) $this->events->emit('suppression.removed', null, null, ['email' => $email, 'reason' => $was, 'source' => 'dashboard']);
            $this->db->commit();
        } catch (\Throwable $t) {
            $this->db->rollBack();
            throw $t;
        }
        return $this->page->back('/suppressions', 'ok', "$email was removed. Mail to it will be sent again.");
    }

    public function export(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        return new Response($this->list->csv(), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="suppressions-' . gmdate('Y-m-d') . '.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    #[Post]
    public function import(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $file = $this->request->file('csv');
        if ($file === null) {
            return $this->page->back('/suppressions', 'error', 'Choose a CSV file to import.');
        }
        if ((int) ($file['size'] ?? 0) > SuppressionList::MAX_IMPORT_BYTES) {
            return $this->page->back('/suppressions', 'error', 'That file is too large. The limit is ' . intdiv(SuppressionList::MAX_IMPORT_BYTES, 1000) . ' KB.');
        }
        $text = (string) file_get_contents((string) $file['tmp_name'], false, null, 0, SuppressionList::MAX_IMPORT_BYTES);
        $r = $this->list->import($text);
        $msg = "Imported {$r['accepted']} " . ($r['accepted'] === 1 ? 'address' : 'addresses') . ". Rejected {$r['rejected']}.";
        if ($r['errors'] !== []) $msg .= ' ' . implode('; ', $r['errors']) . ($r['rejected'] > count($r['errors']) ? '; and more.' : '.');
        return $this->page->back('/suppressions', $r['rejected'] > 0 ? 'error' : 'ok', $msg);
    }
}
