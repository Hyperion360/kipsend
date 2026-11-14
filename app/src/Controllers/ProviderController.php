<?php // app/src/Controllers/ProviderController.php
namespace App\Controllers;
use App\Dashboard\Page;
use App\Provider\{ProviderConfig, ProviderStore, SetupReport};
use Kip\Database;
use Kip\Http\Request;
use Kip\Routing\Auth;

/** The email provider setup page: says in plain words what is wrong, if anything. Admins only. */
#[Auth]
final class ProviderController
{
    public function __construct(private Page $page, private ProviderConfig $provider, private ProviderStore $status, private Database $db, private Request $request) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $stuck = null;
        if ($this->provider->isRelay()) {
            $stuck = (int) ($this->db->one("SELECT COUNT(*) AS n FROM messages WHERE status = 'accepted' AND updated_at < ?", [gmdate('Y-m-d H:i:s', time() - 3600)])['n'] ?? 0);
        }
        return $this->page->render('provider/index', 'provider', 'Email Provider', [
            'checks' => SetupReport::build($this->provider, $this->status->all(), $stuck, null, $this->request->header('host')),
            'provider' => $this->provider,
        ]);
    }
}
