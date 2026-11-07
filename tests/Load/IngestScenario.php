<?php // tests/Load/IngestScenario.php
namespace App\Tests\Load;

/** The log follower on a large synthetic log, alone and with API sends running beside it. */
final class IngestScenario
{
    public function __construct(private string $root, private string $php, private bool $quick, private int $port = 8100) {}

    /** @return array{env:Env,msgs:int,lines:int,bytes:int,key:string,log:string} a migrated data dir holding queued messages and the log that settles them */
    private function prepare(string $label): array
    {
        $env = new Env($this->root, $this->php, $label);
        $db = $env->boot();
        $key = $env->seedSender($db);
        $log = $env->dir . '/mail.log';
        $gen = LogGen::write($log, $this->quick ? 10_000 : 200_000);
        $pdo = Seed::open($env->dir);
        Seed::messages($pdo, $gen['messages'], 1, 1, 1, false, 'queued');
        Seed::checkpoint($pdo);
        return ['env' => $env, 'msgs' => $gen['messages'], 'lines' => $gen['lines'], 'bytes' => $gen['bytes'], 'key' => $key, 'log' => $log];
    }

    private function counts(Env $env): array
    {
        $pdo = Seed::open($env->dir);
        $by = $pdo->query('SELECT status, COUNT(*) FROM messages GROUP BY status')->fetchAll(\PDO::FETCH_KEY_PAIR);
        return ['status' => $by, 'events' => (int) $pdo->query('SELECT COUNT(*) FROM message_events')->fetchColumn(),
            'suppressions' => (int) $pdo->query('SELECT COUNT(*) FROM suppressions')->fetchColumn()];
    }

    /** @return array<string,mixed> */
    public function alone(): array
    {
        $p = $this->prepare('ingest');
        $env = $p['env'];
        try {
            $before = $env->dbMb();
            $r = $env->run([$this->php, '-d', 'opcache.enable_cli=1', '-d', 'memory_limit=64M', $this->root . '/bin/kipsend-logd', '--once', $p['log']]);
            $c = $this->counts($env);
            return $r + ['lines' => $p['lines'], 'msgs' => $p['msgs'], 'logmb' => $p['bytes'] / 1048576, 'lps' => $p['lines'] / max($r['secs'], 1e-9),
                'growth' => $env->dbMb() - $before, 'wal' => $env->walMb()] + $c;
        } finally { $env->cleanup(); }
    }

    /** Sends at $concurrency while the follower works through the log. @return array<string,mixed> */
    public function beside(int $concurrency, bool $withLogd = true): array
    {
        $p = $this->prepare('contend');
        $env = $p['env'];
        try {
            $env->serve($this->port, max(2, $concurrency));
            $url = "http://127.0.0.1:{$this->port}/v1/send";
            $mk = fn (int $off) => fn (int $n): array => ['url' => $url, 'body' => json_encode(['from' => 'a@loadtest.example', 'to' => 'c' . ($off + $n) . '@dest' . (($off + $n) % 200) . '.test', 'subject' => 'Hello', 'text' => 'A short note.']), 'headers' => ["Authorization: Bearer {$p['key']}", 'Content-Type: application/json']];
            HttpLoad::run($mk(900000), 40, $concurrency);
            $logd = null;
            if ($withLogd) {
                $cmd = [$this->php, '-d', 'opcache.enable_cli=1', $this->root . '/bin/kipsend-logd', '--once', $p['log']];
                $logd = proc_open($cmd, [1 => ['file', $env->dir . '/logd.out', 'w'], 2 => ['file', $env->dir . '/logd.err', 'w']], $pipes, $this->root, $env->vars() + ['PATH' => getenv('PATH')]);
            }
            $t = microtime(true);
            $done = $withLogd ? function () use (&$logd): bool { return !proc_get_status($logd)['running']; } : fn () => false;
            $r = HttpLoad::run($mk(0), $withLogd ? PHP_INT_MAX : 600, $concurrency, $withLogd ? $done : null);
            $logdSecs = null; $code = null;
            if ($logd !== null) {
                // The follower may still be finishing when sends stop; wait for it.
                while (proc_get_status($logd)['running']) usleep(50_000);
                $logdSecs = microtime(true) - $t;
                $st = proc_get_status($logd); $code = $st['exitcode'];
                proc_close($logd);
            }
            $err = $logd !== null ? (string) @file_get_contents($env->dir . '/logd.err') : '';
            $c = $this->counts($env);
            return $r + [
                'c' => $concurrency, 'logd' => $withLogd, 'logd_exit' => $code, 'logd_secs' => $logdSecs,
                'busy_api' => $env->logCount($this->port, '/database is locked|General error: 5\b|SQLITE_BUSY|SQLSTATE\[HY000\]/i'),
                'busy_logd' => preg_match_all('/database is locked|SQLITE_BUSY|HY000/i', $err),
                'logd_err' => trim(substr($err, 0, 300)), 'events' => $c['events'], 'status' => $c['status'],
            ];
        } finally { $env->cleanup(); }
    }

    /** @return array{text:string,alone:array<string,mixed>,beside:list<array<string,mixed>>} */
    public function run(): array
    {
        $a = $this->alone();
        $text = sprintf("log: %s lines, %.1f MB, %s messages\nfollower alone: %.1f s, %.0f lines/s, peak memory %.0f MB, database grew %.1f MB (log file left %.1f MB), exit %d\nafter: %s, %s events, %s suppressions\n",
            number_format($a['lines']), $a['logmb'], number_format($a['msgs']), $a['secs'], $a['lps'], $a['rss_mb'] ?? -1, $a['growth'], $a['wal'], $a['code'],
            json_encode($a['status']), number_format($a['events']), number_format($a['suppressions']));
        if ($a['code'] !== 0) $text .= 'follower stderr: ' . substr($a['err'], 0, 400) . "\n";
        $rows = [];
        $cases = [[1, false], [1, true], [4, false], [4, true], [16, true]];
        foreach ($cases as [$c, $w]) {
            $r = $this->beside($c, $w);
            fwrite(STDERR, sprintf("  contention c=%d logd=%s %.1f req/s\n", $c, $w ? 'yes' : 'no', $r['rps']));
            $rows[] = $r;
        }
        $t = array_map(fn ($r) => [$r['c'], $r['logd'] ? 'running' : 'off', $r['rps'], $r['lat']['p50'], $r['lat']['p95'], $r['lat']['p99'], $r['lat']['max'], $r['statuses'][202] ?? 0, array_sum($r['statuses']) - ($r['statuses'][202] ?? 0), $r['busy_api'], $r['busy_logd'], $r['transport_errors'], $r['logd_secs'] === null ? '-' : round($r['logd_secs'], 1), $r['logd_exit'] ?? '-'], $rows);
        $text .= "\nAPI sends beside the follower:\n" . Stats::table(['conc', 'follower', 'req/s', 'p50 ms', 'p95 ms', 'p99 ms', 'max ms', '202', 'other', 'busy (api)', 'busy (logd)', 'conn err', 'follower s', 'exit'], $t);
        foreach ($rows as $r) if ($r['logd_err'] !== '') $text .= "follower stderr (c={$r['c']}): {$r['logd_err']}\n";
        return ['text' => $text, 'alone' => $a, 'beside' => $rows];
    }
}
