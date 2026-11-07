<?php // app/src/Controllers/DashboardController.php
namespace App\Controllers;
use App\Dashboard\{Overview, Page};
use Kip\Routing\Auth;

/** The overview: volume, rates, a 30-day graph and what needs attention. Admins only. */
#[Auth]
final class DashboardController
{
    public function __construct(private Page $page, private Overview $overview) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        return $this->page->render('dashboard/index', 'dashboard', 'Dashboard', $this->overview->load());
    }
}
