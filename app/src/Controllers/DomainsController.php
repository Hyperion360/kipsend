<?php // app/src/Controllers/DomainsController.php
namespace App\Controllers;
use App\Dashboard\{DomainList, Page};
use Kip\Http\Request;
use Kip\Routing\{Auth, Post};

/** Sending domains: list, add (pending), switch on and off by hand. Admins only. */
#[Auth]
final class DomainsController
{
    public function __construct(private Page $page, private DomainList $list, private Request $request) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        return $this->page->render('domains/index', 'domains', 'Domains', ['domains' => $this->list->load()]);
    }

    #[Post]
    public function add(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $name = strtolower($this->request->postStr('name'));
        $bounce = strtolower($this->request->postStr('bounce_domain')) ?: "bounces.$name";
        if (!DomainList::validName($name) || !DomainList::validName($bounce)) {
            return $this->page->back('/domains', 'error', 'Enter a domain name such as example.com. The bounce domain, if you set one, must be a domain name too.');
        }
        if (!$this->list->add($name, $bounce)) {
            return $this->page->back('/domains', 'error', "$name is already on the list.");
        }
        return $this->page->back('/domains', 'ok', "$name was added as pending. It sends nothing until you activate it.");
    }

    #[Post]
    public function activate(string $id = ''): mixed
    {
        return $this->setStatus($id, 'active', 'is active and can send');
    }

    #[Post]
    public function deactivate(string $id = ''): mixed
    {
        return $this->setStatus($id, 'disabled', 'is disabled and sends nothing');
    }

    private function setStatus(string $id, string $status, string $says): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        if (!$this->list->setStatus((int) $id, $status)) return $this->page->back('/domains', 'error', 'That domain no longer exists.');
        return $this->page->back('/domains', 'ok', "The domain $says.");
    }
}
