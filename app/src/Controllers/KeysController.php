<?php // app/src/Controllers/KeysController.php
namespace App\Controllers;
use App\Dashboard\{KeyList, Page};
use App\Mail\ApiKeys;
use Kip\{Database, Http\Request, Http\Response};
use Kip\Routing\{Auth, Post};

/** API keys: list, create (shown once), revoke, change the daily limit. Admins only. */
#[Auth]
final class KeysController
{
    private const MAX_LIMIT = 1_000_000;

    public function __construct(private Page $page, private KeyList $list, private ApiKeys $keys, private Database $db, private Request $request) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        return $this->page->render('keys/index', 'keys', 'API Keys', $this->list->load() + ['defaultLimit' => 200]);
    }

    #[Post]
    public function create(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $name = mb_substr($this->request->postStr('name'), 0, 100);
        $limit = $this->limitValue($this->request->postStr('daily_limit'));
        $domainId = $this->request->postStr('domain_id');
        if ($name === '' || $limit === null) {
            return $this->page->back('/keys', 'error', 'Give the key a name and a daily limit between 1 and ' . number_format(self::MAX_LIMIT) . '.');
        }
        $domain = null;
        if ($domainId !== '') {
            $domain = $this->db->one('SELECT id, name FROM domains WHERE id = ?', [(int) $domainId]);
            if ($domain === null) return $this->page->back('/keys', 'error', 'That domain no longer exists.');
        }
        $plain = $this->keys->create($name, $domain === null ? null : (int) $domain['id'], $limit);
        // Rendered straight from this POST, never redirected: the key is not in a URL,
        // the session or the database, so a reload cannot show it again.
        $html = $this->page->render('keys/created', 'keys', 'New API Key', [
            'plain' => $plain, 'name' => $name, 'limit' => $limit, 'domain' => $domain['name'] ?? null,
        ]);
        return new Response($html, 200, ['Cache-Control' => 'no-store']);
    }

    #[Post]
    public function revoke(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $this->keys->revoke((int) $id);
        return $this->page->back('/keys', 'ok', 'The key was revoked. It stops working right away.');
    }

    #[Post]
    public function limit(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $limit = $this->limitValue($this->request->postStr('daily_limit'));
        if ($limit === null) {
            return $this->page->back('/keys', 'error', 'The daily limit must be a whole number between 1 and ' . number_format(self::MAX_LIMIT) . '.');
        }
        $this->db->query('UPDATE api_keys SET daily_limit = ? WHERE id = ? AND revoked_at IS NULL', [$limit, (int) $id]);
        return $this->page->back('/keys', 'ok', 'The daily limit is now ' . number_format($limit) . '.');
    }

    private function limitValue(string $s): ?int
    {
        return preg_match('/^\d{1,7}$/', $s) === 1 && (int) $s >= 1 && (int) $s <= self::MAX_LIMIT ? (int) $s : null;
    }
}
