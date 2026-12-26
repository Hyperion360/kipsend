<?php // app/src/Controllers/SuppressionsController.php
namespace App\Controllers;
use App\Dashboard\{Page, SuppressionList};
use App\Mail\Suppressions;
use App\Webhooks\Emitter;
use App\Support\Input;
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
        $q = mb_substr(Input::str($this->request, 'q'), 0, 254);
        $page = max(1, min(10000, (int) Input::str($this->request, 'page')));
        $r = $this->list->page($q, $page);
        $keep = $q === '' ? [] : ['q' => $q];
        return $this->page->render('suppressions/index', 'suppressions', 'Suppressions', [
            'q' => $q, 'rows' => $r['rows'], 'now' => gmdate('Y-m-d H:i:s'),
            'newer' => $page > 1 ? '/suppressions?' . http_build_query($keep + ['page' => $page - 1]) : null,
            'older' => $r['more'] ? '/suppressions?' . http_build_query($keep + ['page' => $page + 1]) : null,
            'maxImportMb' => intdiv(SuppressionList::MAX_IMPORT_BYTES, 1_000_000),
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
        \App\Support\Tx::run($this->db, function () use ($email) {
            $was = $this->suppressions->among([$email])[$email] ?? null;
            $this->suppressions->remove($email);
            if ($was !== null) $this->events->emit('suppression.removed', null, null, ['email' => $email, 'reason' => $was, 'source' => 'dashboard']);
        });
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
        // PHP drops a file over upload_max_filesize before this runs, and leaves only the error code.
        $upload = $this->request->files['csv'] ?? null;
        $refused = is_array($upload) && in_array($upload['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        if ($file === null && !$refused) {
            return $this->page->back('/suppressions', 'error', 'Choose a CSV file to import.');
        }
        if ($file === null || (int) ($file['size'] ?? 0) > SuppressionList::MAX_IMPORT_BYTES) {
            return $this->page->back('/suppressions', 'error', 'That file is too large. The limit is ' . intdiv(SuppressionList::MAX_IMPORT_BYTES, 1_000_000) . ' MB.');
        }
        $text = (string) file_get_contents((string) $file['tmp_name'], false, null, 0, SuppressionList::MAX_IMPORT_BYTES);
        $r = $this->list->import($text);
        $msg = "Imported {$r['accepted']} " . ($r['accepted'] === 1 ? 'address' : 'addresses') . ". Rejected {$r['rejected']}.";
        if ($r['lapsed'] > 0) $msg .= " Left out {$r['lapsed']} that had already lapsed.";
        if ($r['errors'] !== []) $msg .= ' ' . implode('; ', $r['errors']) . ($r['rejected'] > count($r['errors']) ? '; and more.' : '.');
        return $this->page->back('/suppressions', $r['rejected'] > 0 ? 'error' : 'ok', $msg);
    }
}
