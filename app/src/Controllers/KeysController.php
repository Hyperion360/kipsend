<?php // app/src/Controllers/KeysController.php
namespace App\Controllers;
use App\Dashboard\{DomainList, KeyList, Page};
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
        return $this->page->render('keys/index', 'keys', 'API Keys', $this->list->load() + ['defaultLimit' => ApiKeys::DEFAULT_DAILY_LIMIT]);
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
        $policy = $this->request->postStr('spam_policy') ?: 'off';
        $minScore = $this->request->postStr('spam_min_score') === '' ? ApiKeys::DEFAULT_MIN_SCORE : $this->minScoreValue($this->request->postStr('spam_min_score'));
        if ($refused = $this->refusePolicy($policy, $minScore)) return $refused;
        $domain = null;
        if ($domainId !== '') {
            $domain = (new DomainList($this->db))->byId((int) $domainId);
            if ($domain === null) return $this->page->back('/keys', 'error', 'That domain no longer exists.');
        }
        try {
            $plain = $this->keys->create($name, $domain === null ? null : (int) $domain['id'], $limit, $policy, $minScore);
        } catch (\InvalidArgumentException $e) {
            return $this->page->back('/keys', 'error', $e->getMessage());
        }
        // Rendered straight from this POST, never redirected: the key is not in a URL,
        // the session or the database, so a reload cannot show it again.
        $html = $this->page->render('keys/created', 'keys', 'New API Key', [
            'plain' => $plain, 'name' => $name, 'limit' => $limit, 'policy' => $policy, 'minScore' => $minScore, 'domain' => $domain['name'] ?? null,
        ]);
        return Page::secret($html);
    }

    #[Post]
    public function revoke(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        if (!$this->keys->revoke((int) $id)) return $this->gone();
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
        $changed = $this->db->query('UPDATE api_keys SET daily_limit = ? WHERE id = ? AND revoked_at IS NULL', [$limit, (int) $id])->rowCount();
        if ($changed === 0) return $this->gone();
        return $this->page->back('/keys', 'ok', 'The daily limit is now ' . number_format($limit) . '.');
    }

    /** Changes how a key treats wording that scores badly. */
    #[Post]
    public function spam(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $policy = $this->request->postStr('spam_policy');
        $min = $this->minScoreValue($this->request->postStr('spam_min_score'));
        if ($refused = $this->refusePolicy($policy, $min)) return $refused;
        $changed = $this->db->query('UPDATE api_keys SET spam_policy = ?, spam_min_score = ? WHERE id = ? AND revoked_at IS NULL', [$policy, $min, (int) $id])->rowCount();
        if ($changed === 0) return $this->gone();
        return $this->page->back('/keys', 'ok', 'The content policy is now ' . $policy . ($policy === 'block' ? ', minimum score ' . $min : '') . '.');
    }

    private function gone(): mixed
    {
        return $this->page->back('/keys', 'error', 'That key does not exist or is already revoked, so nothing changed.');
    }

    /** The redirect for a policy or score we do not take, or null when both are good. */
    private function refusePolicy(string $policy, ?int $minScore): mixed
    {
        if (isset(ApiKeys::POLICIES[$policy]) && $minScore !== null) return null;
        return $this->page->back('/keys', 'error', 'The content policy must be Off, Warn or Block, with a minimum score from 0 to 100.');
    }

    private function minScoreValue(string $s): ?int
    {
        return preg_match('/^\d{1,3}$/', $s) === 1 && (int) $s <= 100 ? (int) $s : null;
    }

    private function limitValue(string $s): ?int
    {
        return preg_match('/^\d{1,7}$/', $s) === 1 && (int) $s >= 1 && (int) $s <= self::MAX_LIMIT ? (int) $s : null;
    }
}
