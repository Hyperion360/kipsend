<?php // app/src/Ops/Services.php
namespace App\Ops;
use App\Dns\{CheckRunner, DkimKeys, DomainChecker, Resolver, ServerChecker};
use App\Mail\{BounceDomains, MtaSts, SenderDomains, Sendmail, SuppressMap, Suppressions, UnsubscribeLinks};
use App\Ops\Postmaster\{Fetch, GooglePostmaster, Snds};
use App\Support\Text;
use Kip\Database;

/**
 * Builds the operations layer from config and lists the jobs of each
 * scheduled task. Every outside dependency can be swapped (DNS, HTTP, the
 * clock, sendmail, the port 25 probe) so tests never touch a network.
 */
final class Services
{
    /** @var array<string,object> */
    private array $made = [];
    /** @var array<string,mixed> */
    private array $k;
    /** The main database file, null for an in-memory or non-file database. */
    private ?string $dbFile;

    /**
     * @param array<string,mixed> $config the full app config
     * @param array{resolver?:Resolver,http?:callable,fetch?:callable,clock?:callable,sendmail?:Sendmail,probe?:callable,shell?:\Closure} $deps (fetch: the reputation pulls' GET/POST client; shell: runs postmap and postqueue)
     */
    public function __construct(private Database $db, array $config, private array $deps = [])
    {
        $this->k = $config['kipsend'];
        $this->dbFile = str_starts_with((string) ($config['db']['dsn'] ?? ''), 'sqlite:') ? substr((string) $config['db']['dsn'], 7) : null;
    }

    private function once(string $name, callable $make): object { return $this->made[$name] ??= $make(); }

    /** The time on this clock, this many seconds from now. */
    public function deadline(int $seconds): int { return ($this->clock())() + $seconds; }
    private function clock(): \Closure { return isset($this->deps['clock']) ? \Closure::fromCallable($this->deps['clock']) : time(...); }
    private function resolver(): Resolver { return $this->deps['resolver'] ?? new Resolver(); }

    public function notifier(): Notifier
    {
        return $this->once('notifier', fn() => new Notifier(
            $this->deps['sendmail'] ?? new Sendmail($this->k['sendmail']),
            (string) ($this->k['alert_email'] ?? ''),
            (string) ($this->k['alert_from'] ?? ''),
            (string) ($this->k['alert_webhook_url'] ?? ''),
            $this->deps['http'] ?? null,
            $this->clock(),
            new \App\Webhooks\UrlGuard(null, $this->deps['url_resolver'] ?? null, $this->alertAllowInternal()),
        ));
    }

    /**
     * Operator opt-in to let the alert POST reach private addresses and plain http (a push service on your own
     * network). The config key wins; the environment variable is read here so the flag works without a config edit.
     * Only 1, true, yes or on turn it on: a stray "0" must not.
     */
    private function alertAllowInternal(): bool
    {
        $v = $this->k['alert_allow_internal'] ?? getenv('KIPSEND_ALERT_ALLOW_INTERNAL');
        return is_bool($v) ? $v : in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on'], true);
    }

    public function alerts(): Alerts { return $this->once('alerts', fn() => new Alerts($this->db, $this->notifier(), $this->clock())); }

    public function breaker(): CircuitBreaker { return $this->once('breaker', fn() => new CircuitBreaker($this->db, $this->alerts(), $this->k['breaker'] ?? [], $this->clock())); }

    public function warmupStart(): int
    {
        return (int) ($this->k['warmup_start'] ?? WarmUp::DEFAULT_START);
    }

    public function warmUp(): WarmUp
    {
        return $this->once('warmup', fn() => new WarmUp($this->db, $this->warmupStart(), (int) ($this->k['warmup_max'] ?? WarmUp::DEFAULT_MAX), $this->clock(), $this->alerts()));
    }

    public function throttle(): Throttle { return $this->once('throttle', fn() => new Throttle($this->db, $this->alerts(), $this->k['postfix_dir'] ?? null, $this->clock(), \App\Provider\ProviderConfig::fromConfig($this->k)->isRelay())); }

    public function blocklists(): Blocklists
    {
        return $this->once('blocklists', fn() => new Blocklists(
            $this->db, $this->resolver(), $this->alerts(), (string) ($this->k['server_ip'] ?? ''),
            $this->k['blocklist_zones'] ?? Blocklists::DEFAULT_ZONES, (string) ($this->k['spamhaus_dqs_key'] ?? ''),
            $this->k['blocklist_removal_urls'] ?? [], $this->clock(),
        ));
    }

    public function googlePostmaster(): GooglePostmaster
    {
        return $this->once('gpt', fn() => new GooglePostmaster(
            $this->db, $this->alerts(), $this->deps['fetch'] ?? new Fetch(),
            (string) ($this->k['gpt_client_id'] ?? ''), (string) ($this->k['gpt_client_secret'] ?? ''), (string) ($this->k['gpt_refresh_token'] ?? ''), $this->clock(),
        ));
    }

    public function snds(): Snds
    {
        return $this->once('snds', fn() => new Snds($this->db, $this->alerts(), $this->deps['fetch'] ?? new Fetch(), (string) ($this->k['snds_key'] ?? ''), $this->clock()));
    }

    public function digest(): Digest
    {
        return $this->once('digest', fn() => new Digest(
            $this->db, $this->alerts(), $this->warmUp(), $this->blocklists()->usesSpamhaus(), $this->clock(),
            ['google' => $this->googlePostmaster()->configured(), 'snds' => $this->snds()->configured()],
        ));
    }

    /** The one place the DNS check runner is wired, shared by the CLI, cron and the dashboard. */
    public function checkRunner(): CheckRunner
    {
        return $this->once('runner', function () {
            $dns = $this->resolver();
            return new CheckRunner(
                $this->db,
                new DomainChecker($dns, $this->k['server_ip'], $this->k['helo_name'], $this->provider(), $this->mtaStsMode()),
                new ServerChecker($dns, $this->k['server_ip'], $this->k['helo_name'], $this->k['probe_hosts'] ?? ServerChecker::DEFAULT_PROBES, $this->deps['probe'] ?? null, $this->provider()),
                $this->dkim(),
                fn() => $this->senderDomainsSync(),
            );
        });
    }

    public function provider(): \App\Provider\ProviderConfig { return $this->once('provider', fn() => \App\Provider\ProviderConfig::fromConfig($this->k)); }

    /** The MTA-STS policy mode, or null when the feature is off. */
    public function mtaStsMode(): ?string { return !empty($this->k['mta_sts']) ? MtaSts::mode((string) ($this->k['mta_sts_mode'] ?? '')) : null; }

    public function dnsConfigured(): bool { return ($this->k['server_ip'] ?? '') !== '' && ($this->k['helo_name'] ?? '') !== ''; }

    /** @return array{ip:string,helo:string} the configured public address and name of this server */
    public function server(): array { return ['ip' => (string) ($this->k['server_ip'] ?? ''), 'helo' => (string) ($this->k['helo_name'] ?? '')]; }

    /** A plain value from the kipsend config block, for screens that show a setting read-only. */
    public function setting(string $key, mixed $default = null): mixed { return $this->k[$key] ?? $default; }

    public function rotation(): \App\Dns\Rotation { return $this->once('rotation', fn() => new \App\Dns\Rotation($this->db, $this->dkim(), $this->dnsConfigured() ? $this->checkRunner() : null)); }

    public function dkim(): DkimKeys { return $this->once('dkim', fn() => new DkimKeys($this->db, (string) $this->k['dkim_dir'])); }

    public function queueSize(): QueueSize { return $this->once('queue', fn() => new QueueSize((string) ($this->k['postqueue_bin'] ?? 'postqueue'), $this->deps['shell'] ?? null, new Settings($this->db), $this->clock())); }

    public function suppressMap(): SuppressMap { return $this->once('suppressmap', fn() => new SuppressMap($this->db, (string) ($this->k['postfix_dir'] ?? ''))); }

    /**
     * Rewrites the Postfix suppression table and, when postmap_bin is set and
     * something changed, rebuilds its hash database. The app never runs postmap
     * on its own authority: with no postmap_bin it only writes the text file.
     */
    public function suppressSync(): string
    {
        if (($this->k['postfix_dir'] ?? '') === '') return 'skipped, postfix_dir not set';
        $settings = new Settings($this->db);
        $w = $this->suppressMap()->write();
        $msg = "{$w['count']} addresses" . ($w['skipped'] > 0 ? ", {$w['skipped']} skipped as unsafe" : '') . ($w['changed'] ? ', file rewritten' : ', file unchanged');
        $bin = (string) ($this->k['postmap_bin'] ?? '');
        if ($bin === '') {
            $settings->delete(SuppressMap::DIRTY_KEY);
            return $msg . ', postmap skipped (postmap_bin not set)';
        }
        $needed = $w['changed'] || $settings->get(SuppressMap::DIRTY_KEY) !== null || !is_file($w['path'] . '.db');
        if (!$needed) return $msg . ', postmap not needed';
        $r = ($this->deps['shell'] ?? Shell::run(...))([$bin, 'hash:' . $w['path']]);
        // Keep the flag on failure so the next run tries again.
        if ($r['code'] !== 0) throw new \RuntimeException('postmap failed: ' . trim(Text::clip($r['out'], 300)));
        $settings->delete(SuppressMap::DIRTY_KEY);
        return $msg . ', postmap ran';
    }

    /** Rewrites the bounce domain list for the root helper. Never touches /etc or Postfix itself. */
    public function bounceDomainsSync(): string
    {
        if (($this->k['postfix_dir'] ?? '') === '') return 'skipped, postfix_dir not set';
        return $this->domainsWritten((new BounceDomains($this->db, (string) $this->k['postfix_dir']))->write());
    }

    /** Rewrites the list of domains port 587 accepts, for the root helper. Run after any change to it. */
    public function senderDomainsSync(): string
    {
        if (($this->k['postfix_dir'] ?? '') === '') return 'skipped, postfix_dir not set';
        return $this->domainsWritten((new SenderDomains($this->db, (string) $this->k['postfix_dir'], !$this->provider()->isRelay()))->write());
    }

    /** @param array{count:int,skipped:int,changed:bool} $w */
    private function domainsWritten(array $w): string
    {
        return "{$w['count']} domains" . ($w['skipped'] > 0 ? ", {$w['skipped']} skipped as unsafe" : '') . ($w['changed'] ? ', file rewritten' : ', file unchanged');
    }

    /** @return array<string, array<string, callable(): ?string>> */
    public function tasks(): array
    {
        return [
            'hourly' => [
                'purge_suppressions' => fn() => $this->purgeSuppressions(),
                'suppress_map' => fn() => $this->suppressSync(),
                'bounce_domains' => fn() => $this->bounceDomainsSync(),
                'sender_domains' => fn() => $this->senderDomainsSync(),
                'purge_dns_cache' => fn() => $this->purgeDnsCache(),
                'circuit_breaker' => fn() => $this->runBreaker(),
                'throttle' => fn() => $this->runThrottle(),
                'blocklist_recheck' => fn() => $this->recheckBlocklists(),
                'reconcile_queued' => fn() => $this->reconcileQueued(),
                'purge_idempotency' => fn() => (new \App\Mail\Idempotency($this->db, $this->clock()))->purgeExpired() . ' removed',
            ],
            'sixhourly' => [
                'domain_checks' => fn(?int $until = null) => $this->domainChecks($until),
                'server_checks' => fn() => $this->serverChecks(),
            ],
            'daily' => [
                'blocklist_check' => fn(?int $until = null) => $this->blocklistCheck($until),
                'postmaster_google' => fn() => $this->googlePostmaster()->run(),
                'postmaster_snds' => fn() => $this->snds()->run(),
                'warmup_advance' => fn() => $this->warmUp()->advance()['detail'],
                'retention' => fn() => $this->retention(),
                'database_maintenance' => fn() => $this->databaseMaintenance(),
                'digest' => fn() => $this->sendDigest(),
            ],
        ];
    }

    private function purgeSuppressions(): string { return (new Suppressions($this->db))->purgeExpired() . ' removed'; }

    private function reconcileQueued(): string { return (new \App\Mail\Reconciler($this->db, $this->clock()))->run() . ' marked failed'; }

    private function purgeDnsCache(): string
    {
        // Verdicts live an hour at most; a day-old row is dead weight.
        return $this->db->query('DELETE FROM dns_cache WHERE checked_at < ?', [gmdate('Y-m-d H:i:s', ($this->clock())() - 86400)])->rowCount() . ' removed';
    }

    private function runBreaker(): string
    {
        $paused = array_filter($this->breaker()->evaluate(), fn($r) => $r['state'] === 'paused');
        return count($paused) . ' paused';
    }

    private function runThrottle(): string
    {
        $r = $this->throttle()->run();
        if ($r['groups'] === []) return 'skipped, mail goes through a relay';
        return implode(', ', array_map(fn($g, $s) => "$g level {$s['level']}", array_keys($r['groups']), $r['groups'])) . ($r['written'] ? ', fragment rewritten' : '');
    }

    private function recheckBlocklists(): string
    {
        if (($this->k['server_ip'] ?? '') === '') return 'skipped, server_ip not set';
        return count($this->blocklists()->check(true)) . ' listed zones rechecked';
    }

    private function blocklistCheck(?int $until = null): string
    {
        if (($this->k['server_ip'] ?? '') === '') return 'skipped, server_ip not set';
        $r = $this->blocklists()->check(false, $until);
        $n = array_count_values(array_column($r, 'status'));
        $left = $this->blocklists()->zoneCount() - count($r);
        return ($n['listed'] ?? 0) . ' listed, ' . ($n['clear'] ?? 0) . ' clear, ' . ($n['unknown'] ?? 0) . ' unknown'
            . ($left > 0 ? ", $left not checked, out of time" : '')
            . ($this->blocklists()->usesSpamhaus() ? '' : ', Spamhaus skipped (no key)');
    }

    private function retention(): string
    {
        $r = (new Retention($this->db))->run((int) ($this->k['retention_days'] ?? 30), ($this->clock())(), (int) ($this->k['unsubscribe_days'] ?? UnsubscribeLinks::DAYS));
        return "{$r['messages']} messages, {$r['events']} events, {$r['webhook_events']} webhook events and {$r['webhook_deliveries']} deliveries deleted";
    }

    /** The daily task is the only schedule: the planner refresh runs every day, the file upkeep on Sundays only (UTC). */
    private function databaseMaintenance(): string
    {
        // Daily, cheap, and advisory: lets the planner refresh statistics for the indexes it relies on.
        try {
            $this->db->all('PRAGMA optimize');
        } catch (\PDOException) {
        }
        if (gmdate('w', ($this->clock())()) !== '0') return 'skipped, runs on Sundays';
        $file = $this->dbFile !== null && $this->dbFile !== ':memory:' && $this->dbFile !== '' ? $this->dbFile : null;
        return (new Maintenance($this->db, $file, (int) ($this->k['maintenance_min_bytes'] ?? 67_108_864)))->run();
    }

    private function sendDigest(): string
    {
        if (($this->k['alert_email'] ?? '') === '') return 'skipped, alert_email not set';
        $d = $this->digest()->build();
        $r = $this->notifier()->email($d['subject'], $d['body']);
        if ($r['email'] !== true) throw new \RuntimeException('the digest email could not be handed to sendmail: ' . implode('; ', $r['errors']));
        return 'sent';
    }

    /** @param ?int $until no domain check starts after this time on the clock; cron passes none */
    private function domainChecks(?int $until = null): string
    {
        if (!$this->dnsConfigured()) return 'skipped, server_ip or helo_name not set';
        $errors = [];
        $n = 0;
        // Longest unchecked first (never checked sorts before any time), so a cut-short run does not leave the same ones behind.
        $domains = $this->db->all('SELECT name, status FROM domains ORDER BY (SELECT MAX(checked_at) FROM dns_checks WHERE domain_id = domains.id), id');
        foreach ($domains as $d) {
            if ($until !== null && ($this->clock())() >= $until) break;
            try {
                $out = $this->checkRunner()->runDomain($d['name']);
                $n++;
                if ($out === null || $d['status'] !== 'active') continue;
                $this->alertDomain($d['name'], $out['results']);
            } catch (\Throwable $e) {
                $errors[] = $d['name'] . ': ' . $e->getMessage();
            }
        }
        if ($errors !== []) throw new \RuntimeException(implode('; ', $errors));
        $left = count($domains) - $n;
        return $left === 0 ? "$n domains checked" : "$n of " . count($domains) . ' domains checked, the rest on the next scheduled run';
    }

    /** @param list<\App\Dns\CheckResult> $results */
    private function alertDomain(string $name, array $results): void
    {
        $bad = fn(string $status) => array_filter($results, fn($r) => $r->status === $status);
        $lines = function (array $rs): string {
            $t = [];
            foreach ($rs as $r) $t[] = "- {$r->name}: {$r->message}" . ($r->expected !== null ? "\n  Publish: {$r->expected}" : '');
            return implode("\n", $t);
        };
        $title = "DNS for $name";
        $prev = $this->db->one('SELECT state FROM alerts WHERE "key" = ?', ["dns:$name"])['state'] ?? null;
        // Tell webhook endpoints once, on the change into FAIL. Emit before recording the state: if recording fails, the
        // next run still sees the old state and emits again (a duplicate), never a lost event.
        if ($bad('fail') !== [] && $prev !== Alerts::FAIL) {
            $id = (int) ($this->db->one('SELECT id FROM domains WHERE name = ?', [$name])['id'] ?? 0);
            if ($id > 0) {
                (new \App\Webhooks\Emitter($this->db))->emit('domain.dns_failed', $id, null, [
                    'checks' => array_values(array_map(fn($r) => ['name' => $r->name, 'message' => $r->message], $bad('fail'))),
                ]);
            }
        }
        if ($bad('fail') !== []) $this->alerts()->report("dns:$name", Alerts::FAIL, "$title is broken", $lines($bad('fail') + $bad('warn')));
        elseif ($bad('warn') !== []) $this->alerts()->report("dns:$name", Alerts::WARN, "$title needs attention", $lines($bad('warn')));
        elseif ($bad('unknown') === []) $this->alerts()->report("dns:$name", Alerts::OK, $title, "All checks for $name pass.");
        // Only lookups that could not finish: say nothing, a flaky resolver is not a broken record.
    }


    private function serverChecks(): string
    {
        if (!$this->dnsConfigured()) return 'skipped, server_ip or helo_name not set';
        $results = $this->checkRunner()->runServer();
        foreach ($results as $r) {
            $state = match ($r->status) { 'fail' => Alerts::FAIL, 'warn' => Alerts::WARN, 'pass' => Alerts::OK, default => null };
            if ($state === null) continue;
            $this->alerts()->report("server:{$r->name}", $state, "Server check {$r->name}", $r->message . ($r->expected !== null ? "\nFix: {$r->expected}" : ''));
        }
        return count($results) . ' checks';
    }
}
