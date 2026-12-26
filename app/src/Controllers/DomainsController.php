<?php // app/src/Controllers/DomainsController.php
namespace App\Controllers;
use App\Dashboard\{DmarcScreen, DomainDetail, DomainList, Page};
use App\Dns\Records;
use App\Ops\Services;
use App\Support\Input;
use Kip\Http\{Request, Response};
use Kip\Routing\{Auth, Post};

/** Sending domains: list, add (pending), switch on and off by hand, and a detail screen with DNS records, checks and DKIM rotation. Admins only. */
#[Auth]
final class DomainsController
{
    public function __construct(
        private Page $page,
        private DomainList $list,
        private Request $request,
        private DomainDetail $detail,
        private Services $services,
        private DmarcScreen $dmarcScreen,
    ) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        return $this->page->render('domains/index', 'domains', 'Domains', ['domains' => $this->list->load()]);
    }

    /** /domains/show/{id}: a dotted domain name cannot be a path segment, so the screen is addressed by id. */
    public function show(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $found = $this->detail->find((int) $id);
        if ($found === null) return $this->missing();
        $server = $this->services->server();
        return $this->page->render('domains/show', 'domains', $found['domain']['name'], $found + [
            'records' => Records::for($found['domain'], $found['keys'], $server['ip'], $server['helo'], $this->services->provider(), $this->services->mtaStsMode()),
            'configured' => $this->services->dnsConfigured(),
        ]);
    }

    /** /domains/dmarc/{id}: what receivers reported about mail claiming to be from this domain. */
    public function dmarc(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $after = substr(Input::str($this->request, 'after'), 0, 64);
        $found = $this->dmarcScreen->show((int) $id, $after);
        if ($found === null) return $this->missing();
        $server = $this->services->server();
        $provider = $this->services->provider();
        // The DMARC row and, for a bounce domain elsewhere, the row that lets it take the reports.
        $records = array_filter(Records::for($found['domain'], [], $server['ip'], $server['helo'], $provider), fn ($r) => str_contains($r['host'], '_dmarc.'));
        return $this->page->render('domains/dmarc', 'domains', 'DMARC Reports for ' . $found['domain']['name'], $found + [
            'records' => array_values($records), 'relay' => $provider->isRelay(), 'after' => $after,
        ]);
    }

    /** Runs every DNS check for the domain now, instead of waiting for the six-hourly job. */
    #[Post]
    public function check(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $name = $this->nameOf($id);
        if ($name === null) return $this->page->back('/domains', 'error', 'That domain no longer exists.');
        $to = '/domains/show/' . (int) $id;
        if (!$this->services->dnsConfigured()) {
            return $this->page->back($to, 'error', 'DNS checks need the server address and name. Set KIPSEND_SERVER_IP and KIPSEND_HELO_NAME, then try again.');
        }
        try {
            $out = $this->services->checkRunner()->runDomain($name);
        } catch (\Throwable $e) {
            return $this->page->back($to, 'error', 'The checks could not finish: ' . mb_strcut(mb_scrub($e->getMessage(), 'UTF-8'), 0, 200, 'UTF-8'));
        }
        $bad = count(array_filter($out['results'] ?? [], fn ($r) => $r->status === 'fail'));
        $text = 'Checked ' . count($out['results'] ?? []) . ' records. ' . ($bad === 0 ? 'None are failing.' : "$bad failing.")
            . ($out['activated'] ?? false ? " $name passed the gate checks and is now active." : '');
        return $this->page->back($to, $bad === 0 ? 'ok' : 'error', $text);
    }

    #[Post]
    public function generatekey(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $r = $this->services->rotation()->generate((int) $id);
        return $this->page->back('/domains/show/' . (int) $id, $r['ok'] ? 'ok' : 'error', $r['message']);
    }

    #[Post]
    public function activatekey(string $id = ''): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $r = $this->services->rotation()->activate((int) $id);
        return $this->page->back('/domains/show/' . (int) $id, $r['ok'] ? 'ok' : 'error', $r['message']);
    }

    private function missing(): Response
    {
        return new Response($this->page->render('dashboard/missing', 'domains', 'Domain Not Found', ['what' => 'domain', 'back' => '/domains']), 404);
    }

    private function nameOf(string $id): ?string
    {
        return $this->list->nameOf((int) $id);
    }

    #[Post]
    public function add(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $name = strtolower(trim($this->request->postStr('name')));
        $error = $this->list->register($name, $this->request->postStr('bounce_domain'));
        if ($error !== null) return $this->page->back('/domains', 'error', $error);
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
        // Before the status flips: a domain that may send has to sign.
        if ($status === 'active') $this->services->checkRunner()->startSigning((int) $id);
        if (!$this->list->setStatus((int) $id, $status)) return $this->page->back('/domains', 'error', 'That domain no longer exists.');
        return $this->page->back('/domains', 'ok', "The domain $says.");
    }
}
