<?php // app/src/Controllers/SettingsController.php
namespace App\Controllers;
use App\Dashboard\{Page, SendingHealth};
use App\Mail\UnsubscribeLinks;
use App\Ops\Services;
use App\Support\Text;
use Kip\Http\Request;
use Kip\Routing\{Auth, Post};

/** Sending health in plain words, plus the two safe actions on it: resume a paused sender, run every check now. Admins only. */
#[Auth]
final class SettingsController
{
    public function __construct(private Page $page, private SendingHealth $health, private Services $services, private Request $request) {}

    public function index(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        // The send path reads the cap the same way (WarmUp::currentCap), so the page shows the number actually enforced.
        $h = $this->health->load($this->services->warmupStart());
        return $this->page->render('settings/index', 'settings', 'Settings', $h + [
            // Asked of the mail server, not the database; null means it could not be read.
            // The last reading rides in the page's one query; a stale one costs one postqueue call and one write, at most once a minute.
            'queue' => $this->services->queueSize()->count($h['queue_cache'], true),
            'retentionDays' => $history = (int) $this->services->setting('retention_days', 30),
            'linkDays' => UnsubscribeLinks::days((int) $this->services->setting('unsubscribe_days', UnsubscribeLinks::DAYS), $history),
            'postmap' => (string) $this->services->setting('postmap_bin', '') !== '',
        ]);
    }

    /** Lifts a circuit-breaker pause. Rates are judged only on mail sent from now on. */
    #[Post]
    public function resume(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $kind = $this->request->postStr('kind');
        $id = (int) $this->request->postStr('id');
        $table = ['domain' => 'domains', 'key' => 'api_keys'][$kind] ?? null;
        $name = $table === null ? null : $this->health->nameOf($table, $id);
        if ($name === null) return $this->page->back('/settings', 'error', 'That sender no longer exists.');
        // Resume works by name, so two keys with one name would both be lifted. Key names are labels the operator chose.
        $n = $this->services->breaker()->resume($kind, $name);
        if ($n === 0) return $this->page->back('/settings', 'error', "$name was not paused.");
        return $this->page->back('/settings', 'ok', "$name is sending again. Rates are judged only on mail sent from now on.");
    }

    /** Runs the DNS checks (server and every domain) and the blocklist check now, instead of waiting for cron. */
    #[Post]
    public function checks(): mixed
    {
        if ($denied = $this->page->guard()) return $denied;
        $jobs = $this->services->tasks();
        $lines = [];
        $failed = false;
        // nginx and php-fpm give a web request 60 seconds, and a domain whose name server is dead takes about 20.
        // Blocklist lookups and domain checks stop starting in time to answer; cron has no limit.
        $until = $this->services->deadline(25);
        foreach (['server_checks' => $jobs['sixhourly']['server_checks'], 'blocklist_check' => fn() => $jobs['daily']['blocklist_check']($until), 'domain_checks' => fn() => $jobs['sixhourly']['domain_checks']($until)] as $name => $job) {
            try {
                $lines[] = str_replace('_', ' ', $name) . ': ' . $job();
            } catch (\Throwable $e) {
                $failed = true;
                $lines[] = str_replace('_', ' ', $name) . ' failed: ' . Text::clip($e->getMessage(), 160);
            }
        }
        return $this->page->back('/settings', $failed ? 'error' : 'ok', implode('. ', $lines) . '.');
    }
}
