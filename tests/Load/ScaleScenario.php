<?php // tests/Load/ScaleScenario.php
namespace App\Tests\Load;

use Kip\Testing\TestClient;

/** Dashboard pages, query plans and cron jobs on a database that has been in use for a long time. */
final class ScaleScenario
{
    public function __construct(private string $root, private string $php, private bool $quick, private int $port = 8100) {}

    /** @return list<array{string,string}> label, path */
    private function pages(): array
    {
        $pid = Seed::pid(500000 % ($this->quick ? 5000 : 1000000));
        $mid = $this->quick ? 2500 : 500000;
        return [
            ['overview', '/dashboard'],
            ['messages, newest page', '/messages'],
            ['messages, page 2', '/messages?page=2'],
            ['messages, page 400 (offset 10,000)', '/messages?page=400'],
            ['messages, page 10000 (the last allowed)', '/messages?page=10000'],
            ['messages, status=bounced', '/messages?status=bounced'],
            ['messages, status=bounced + date range', '/messages?status=bounced&from=' . gmdate('Y-m-d', time() - 20 * 86400) . '&until=' . gmdate('Y-m-d', time() - 10 * 86400)],
            ['messages, one recipient', '/messages?recipient=' . urlencode(Seed::rcpt($mid))],
            ['messages, recipient prefix', '/messages?recipient=' . urlencode('user' . $mid . '*')],
            ['messages, one domain', '/messages?domain=loadtest.example'],
            ['messages, rare status (failed)', '/messages?status=failed'],
            ['messages, rare status, deep page', '/messages?status=failed&page=2000'],
            ['message detail', '/messages/show/' . $pid],
            ['suppressions, first page', '/suppressions'],
            ['suppressions, page 2', '/suppressions?page=2'],
            ['suppressions, page 8000', '/suppressions?page=8000'],
            ['suppressions, search exact', '/suppressions?q=' . urlencode('sup12345@blocked345.test')],
            ['suppressions, search prefix', '/suppressions?q=sup123'],
            ['suppressions, search by domain text', '/suppressions?q=blocked77.test'],
            ['settings', '/settings'],
            ['keys', '/keys'],
            ['domains', '/domains'],
            ['webhooks', '/webhooks'],
            ['suppressions CSV export', '/suppressions/export'],
        ];
    }

    private function fetch(string $url, string $jar, ?string $post = null): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 300]);
        if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $post); }
        $body = (string) curl_exec($ch);
        $r = ['code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'secs' => curl_getinfo($ch, CURLINFO_TOTAL_TIME), 'bytes' => strlen($body), 'body' => $body];
        curl_close($ch);
        return $r;
    }

    /** Fills the data directory. @return array{secs:float,mb:float,counts:array<string,int>} */
    private function seed(Env $env): array
    {
        $t = microtime(true);
        $db = $env->boot();
        $env->seedSender($db, 'off', 5);
        unset($db);
        $pdo = Seed::open($env->dir);
        $n = $this->quick ? 5000 : 1_000_000;
        Seed::messages($pdo, $n, 90, 5, 1);
        Seed::suppressions($pdo, $this->quick ? 1000 : 200_000);
        Seed::webhookHistory($pdo, $this->quick ? 500 : 100_000, 90);
        Seed::admin($pdo);
        $pdo->exec('ANALYZE');                       // the app never runs this itself; see docs/performance.md
        Seed::checkpoint($pdo);
        $counts = [];
        foreach (['messages', 'message_events', 'queue_links', 'suppressions', 'daily_stats', 'webhook_events', 'webhook_deliveries'] as $tb) $counts[$tb] = (int) $pdo->query("SELECT COUNT(*) FROM $tb")->fetchColumn();
        return ['secs' => microtime(true) - $t, 'mb' => $env->dbMb(), 'counts' => $counts];
    }

    /** Runs one page in process: queries issued, plan lines, any scan. @return array{queries:int,plan:string,flags:list<string>} */
    private function plan(\Kip\App $app, TestClient $c, string $path): array
    {
        $db = $app->container->make(\Kip\Database::class);
        $sql = [];
        $db->onQuery(function (string $q) use (&$sql): void { $sql[] = $q; });
        [$route, $qs] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($qs, $query);
        $res = $c->get($route, $query);
        $db->onQuery(static fn () => null);
        $page = array_values(array_filter($sql, fn ($q) => !preg_match('/FROM users\b/', $q)));
        $plans = [];
        $flags = [];
        foreach ($page as $q) {
            $params = array_fill(0, substr_count($q, '?'), 1);
            try {
                $lines = array_column($db->all('EXPLAIN QUERY PLAN ' . $q, $params), 'detail');
            } catch (\Throwable $e) { $lines = ['(could not explain: ' . $e->getMessage() . ')']; }
            $plans[] = implode("\n", $lines);
            foreach ($lines as $l) {
                if (preg_match('/^SCAN (messages|message_events|queue_links|suppressions|daily_stats|webhook_events|webhook_deliveries)\b(?! USING COVERING INDEX)/', $l) && !str_contains($l, 'USING')) $flags[] = "bare scan: $l";
                elseif (preg_match('/^SCAN (messages|message_events|suppressions|daily_stats)\b.*USING (COVERING )?INDEX/', $l)) $flags[] = "walks an index in order (cheap only when a LIMIT stops it): $l";
                if (str_contains($l, 'TEMP B-TREE')) $flags[] = "sort: $l";
            }
        }
        return ['status' => $res->status, 'queries' => count($page), 'plan' => implode("\n--\n", $plans), 'flags' => array_values(array_unique($flags))];
    }

    private function login(string $base, string $jar): bool
    {
        $p = $this->fetch("$base/auth/login", $jar);
        if (!preg_match('/name="_token" value="([^"]+)"/', $p['body'], $m)) return false;
        $r = $this->fetch("$base/auth/attempt", $jar, http_build_query(['_token' => $m[1], 'email' => 'boss@load.test', 'password' => 'loadtest']));
        return $this->fetch("$base/dashboard", $jar)['code'] === 200;
    }

    /** @return array<string,mixed> */
    public function run(): array
    {
        $env = new Env($this->root, $this->php, 'scale');
        $out = ['text' => ''];
        try {
            fwrite(STDERR, "  seeding...\n");
            $seed = $this->seed($env);
            $out['seed'] = $seed;
            $text = sprintf("seeded in %.0f s, database %.0f MB; rows: %s\n", $seed['secs'], $seed['mb'], json_encode($seed['counts']));

            // 1. End-to-end page latency over HTTP, one logged-in browser, one server process.
            $env->serve($this->port, 1);
            $base = "http://127.0.0.1:{$this->port}";
            $jar = $env->dir . '/cookies.txt';
            if (!$this->login($base, $jar)) throw new \RuntimeException('could not log in to the dashboard');
            $reps = $this->quick ? 5 : 15;
            $rows = [];
            foreach ($this->pages() as [$label, $path]) {
                $first = $this->fetch($base . $path, $jar);
                $ts = [];
                $bytes = $first['bytes'];
                for ($i = 0; $i < $reps; $i++) { $r = $this->fetch($base . $path, $jar); $ts[] = $r['secs']; }
                $l = Stats::latency($ts);
                $rows[$label] = ['path' => $path, 'code' => $first['code'], 'bytes' => $bytes, 'first' => $first['secs'] * 1000, 'p50' => $l['p50'], 'p95' => $l['p95'], 'max' => $l['max']];
                fwrite(STDERR, sprintf("  %-44s %3d  %8.1f ms\n", $label, $first['code'], $l['p50']));
            }
            $env->stopServers();
            $out['pages'] = $rows;
            $text .= "\nPage latency over HTTP (milliseconds; first = first request after the server warmed, then $reps timed requests):\n"
                . Stats::table(['page', 'status', 'KB', 'first', 'p50', 'p95', 'max'], array_map(fn ($l, $r) => [$l, $r['code'], round($r['bytes'] / 1024, 1), $r['first'], $r['p50'], $r['p95'], $r['max']], array_keys($rows), $rows));

            // 2. Query plans, in process.
            $planApp = $env->makeApp(['env' => 'dev', 'cache_db' => null, 'log_db' => null]);   // dev has no page cache, so every page runs its query
            $c = (new TestClient($planApp))->actingAs(1);
            $plans = [];
            foreach ($this->pages() as [$label, $path]) {
                if ($path === '/suppressions/export') continue;
                $plans[$label] = $this->plan($planApp, $c, $path);
            }
            $out['plans'] = $plans;
            $text .= "\nQuery count and plan check (the framework's two user lookups excluded):\n";
            foreach ($plans as $label => $p) {
                $text .= sprintf("- %s: status %d, %d quer%s%s\n", $label, $p['status'], $p['queries'], $p['queries'] === 1 ? 'y' : 'ies', $p['flags'] ? '; FLAGS: ' . implode(' | ', $p['flags']) : '; no scan, no sort');
            }
            $text .= "\nFull plans:\n";
            foreach ($plans as $label => $p) $text .= "[$label]\n" . $p['plan'] . "\n";

            // 3. CSV export memory, under the memory limit the shipped FPM pool uses.
            $probe = '$_SERVER["argv"]=[];require "vendor/autoload.php";putenv("KIP_ENV=prod");$cfg=require "config.php";$app=new Kip\App($cfg+["views"=>$cfg["app_dir"]."/views"]);'
                . '$r=(new Kip\Testing\TestClient($app))->actingAs(1)->get("/suppressions/export");echo $r->status," ",strlen($r->body)," ",round(memory_get_peak_usage(true)/1048576)," MB\n";';
            foreach (['128M', '-1'] as $lim) {
                $e = $env->run([$this->php, '-d', "memory_limit=$lim", '-r', $probe]);
                $out['export_' . $lim] = $e;
                $text .= sprintf("\nCSV export with memory_limit=%s: exit %d, %s, %.1f s, peak RSS %.0f MB%s\n", $lim, $e['code'], trim($e['out']) ?: 'no output', $e['secs'], $e['rss_mb'] ?? -1, $e['code'] !== 0 ? ' | ' . trim(substr($e['err'], 0, 160)) : '');
            }

            // 4. Cron at this scale.
            $cron = [];
            // hourly runs twice: under PHP's stock 128M limit, then unlimited, so a memory failure still leaves the timings.
            foreach (['hourly:128M', 'hourly:-1', 'sixhourly:128M', 'daily:128M'] as $spec) {
                [$task, $lim] = explode(':', $spec);
                $e = $env->run([$this->php, '-d', 'opcache.enable_cli=1', '-d', "memory_limit=$lim", $this->root . '/bin/kipsend-cron', $task]);
                $cron[$task . ($lim === '-1' ? '_nolimit' : '')] = $e;
                $text .= sprintf("\ncron %s (memory_limit %s): exit %d, %.1f s in total, peak RSS %.0f MB, WAL %.0f MB afterwards\n%s", $task, $lim, $e['code'], $e['secs'], $e['rss_mb'] ?? -1, $env->walMb(), $e['out']);
                if ($e['code'] !== 0 && trim($e['err']) !== '') $text .= 'stderr: ' . substr(preg_replace('/^.*?\n/', '', $e['err']), 0, 300) . "\n";
            }
            $out['cron'] = $cron;
            $pdo = Seed::open($env->dir);
            $after = [];
            foreach (['messages', 'message_events', 'queue_links', 'webhook_events', 'webhook_deliveries'] as $tb) $after[$tb] = (int) $pdo->query("SELECT COUNT(*) FROM $tb")->fetchColumn();
            $text .= 'rows after the daily run: ' . json_encode($after) . sprintf("; file size %.0f MB (VACUUM is not run by the app)\n", $env->dbMb());
            $text .= "\nRetention delete plans:\n";
            foreach ([
                'message_events' => 'DELETE FROM message_events WHERE created_at < ? OR message_id IN (SELECT id FROM messages WHERE created_at < ?)',
                'queue_links' => 'DELETE FROM queue_links WHERE message_id IN (SELECT id FROM messages WHERE created_at < ?)',
                'messages' => 'DELETE FROM messages WHERE created_at < ?',
            ] as $k => $q) {
                $lines = array_column($pdo->query('EXPLAIN QUERY PLAN ' . str_replace('?', "'2026-01-01'", $q))->fetchAll(\PDO::FETCH_ASSOC), 'detail');
                $text .= "[$k] " . implode(' / ', $lines) . "\n";
            }
            $out['text'] = $text;
            return $out;
        } finally { $env->cleanup(); }
    }
}
