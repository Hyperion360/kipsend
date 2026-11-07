<?php // tests/Load/ApiScenario.php
namespace App\Tests\Load;

/** POST /v1/send throughput, latency and errors at several concurrency levels. */
final class ApiScenario
{
    public function __construct(private string $root, private string $php, private bool $quick, private int $port = 8100) {}

    /** Invented phrases (nothing real): word pairs built from syllables, in four categories. */
    public static function phraseFile(string $path, int $count = 884): void
    {
        $syl = ['zor', 'blef', 'quin', 'ma', 'tro', 'vex', 'lum', 'dri', 'sol', 'pa', 'nek', 'fro', 'gli', 'wam', 'tek', 'bru'];
        $cats = ['urgency' => [], 'money' => [], 'shady' => [], 'overpromise' => []];
        $names = array_keys($cats);
        for ($i = 0; $i < $count; $i++) {
            $a = $syl[$i % 16] . $syl[intdiv($i, 16) % 16] . $syl[intdiv($i, 256) % 16];
            $b = $syl[($i * 7) % 16] . $syl[($i * 3 + 5) % 16];
            $cats[$names[$i % 4]][] = "$a $b";
        }
        file_put_contents($path, json_encode(['categories' => $cats]));
    }

    private static function body(int $n, bool $hit): string
    {
        $text = "Hi there,\n\nThanks for your order #" . (10000 + $n) . ". Your invoice is ready and the receipt is attached to your account page. "
            . "If anything looks wrong, reply to this message and the team will sort it out within a working day.\n\n"
            . ($hit ? "Bonus: zorzorzor zorbef\n\n" : '') . "Best,\nThe Billing Team\n";
        return json_encode([
            'from' => 'Billing <hello@loadtest.example>', 'to' => 'u' . $n . '@dest' . ($n % 200) . '.test',
            'subject' => 'Your invoice ' . (10000 + $n) . ' is ready', 'text' => $text,
            'html' => '<p>Hi there,</p><p>Thanks for your order <b>#' . (10000 + $n) . '</b>. Your invoice is ready.</p><p>Best,<br>The Billing Team</p>',
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{scorer?:bool,sendmail?:string,workers?:int,root?:string,label:string} $c
     * @return array<string,mixed>
     */
    public function cell(array $c, int $concurrency, int $total): array
    {
        $root = $c['root'] ?? $this->root;
        $env = new Env($root, $this->php, 'api');
        try {
            $db = $env->boot();
            $key = $env->seedSender($db, ($c['scorer'] ?? false) ? 'warn' : 'off');
            $vars = [];
            if ($c['scorer'] ?? false) {
                self::phraseFile($env->dir . '/phrases.json');
                $vars = ['KIPSEND_CONTENT_SCORER' => 'App\\Mail\\Content\\PhraseListScorer', 'KIPSEND_SPAM_PHRASES_FILE' => $env->dir . '/phrases.json'];
            }
            if (($c['sendmail'] ?? 'fake') === 'light') {
                // A sendmail that reads the message and discards it: isolates the cost of the fake script's extra commands.
                file_put_contents($env->dir . '/light-sendmail', "#!/bin/sh\ncat >/dev/null\n");
                chmod($env->dir . '/light-sendmail', 0755);
                $vars['KIPSEND_SENDMAIL'] = $env->dir . '/light-sendmail';
            }
            unset($db);
            $workers = $c['workers'] ?? max(1, $concurrency);
            $env->serve($this->port, $workers, $vars);
            $url = "http://127.0.0.1:{$this->port}/v1/send";
            $mk = fn (int $off) => fn (int $n): array => ['url' => $url, 'body' => self::body($off + $n, $n % 5 === 0), 'headers' => ["Authorization: Bearer $key", 'Content-Type: application/json']];
            HttpLoad::run($mk(900000), 60, $concurrency);          // warm opcache and the workers
            $r = HttpLoad::run($mk(0), $total, $concurrency);
            $spooled = count(glob($env->spool . '/*.eml') ?: []);
            $r += [
                'busy' => $env->logCount($this->port, '/database is locked|General error: 5\b|SQLITE_BUSY/i'),
                'phperr' => $env->logCount($this->port, '/PHP (Fatal|Warning|Notice)|Uncaught/'),
                'spooled' => $spooled, 'label' => $c['label'], 'c' => $concurrency, 'workers' => $workers,
            ];
            return $r;
        } finally {
            $env->cleanup();
        }
    }

    /** A throw-away copy of the code with one setting changed, to measure what the shipped value costs. $edit gets the code dir. */
    public function patchedRoot(string $tmp, string $name, \Closure $edit): string
    {
        $code = "$tmp/$name";
        mkdir($code . '/vendor', 0777, true);
        foreach (['app', 'public', 'bin', 'config.php'] as $f) exec('cp -R ' . escapeshellarg("$this->root/$f") . ' ' . escapeshellarg("$code/$f"));
        foreach (glob("$this->root/vendor/*") as $v) {
            if (basename($v) === 'kip') continue;
            symlink($v, $code . '/vendor/' . basename($v));
        }
        exec('cp -R ' . escapeshellarg("$this->root/vendor/kip") . ' ' . escapeshellarg("$code/vendor/kip"));
        $edit($code);
        return $code;
    }

    private static function replaceOnce(string $file, string $from, string $to): void
    {
        $src = (string) file_get_contents($file);
        $out = str_replace($from, $to, $src, $n);
        if ($n !== 1) throw new \RuntimeException("could not patch the copy of " . basename($file));
        file_put_contents($file, $out);
    }

    /** What the scorer costs one request in isolation: build it from the phrase file (the app does this per request), then score one message. */
    public function scorerCost(): string
    {
        $f = rtrim(sys_get_temp_dir(), '/') . '/kipsend-load-phrases-' . bin2hex(random_bytes(3)) . '.json';
        self::phraseFile($f);
        try {
            $reps = 200;
            $t = microtime(true);
            for ($i = 0; $i < $reps; $i++) $s = new \App\Mail\Content\PhraseListScorer(['spam_phrases_file' => $f], fn () => null);
            $build = (microtime(true) - $t) / $reps * 1000;
            $body = json_decode(self::body(1, false), true);
            $t = microtime(true);
            for ($i = 0; $i < $reps; $i++) $s->score($body['subject'], $body['text'], $body['html']);
            $score = (microtime(true) - $t) / $reps * 1000;
            return sprintf("scorer cost per request, in isolation: build from the 884-phrase file %.2f ms, score one short message %.2f ms\n", $build, $score);
        } finally { @unlink($f); }
    }

    /** @return array{rows:list<array<string,mixed>>,text:string} */
    public function run(): array
    {
        $total = $this->quick ? 300 : 2000;
        $rows = [];
        $cells = [];
        foreach ([1, 4, 16] as $c) $cells[] = [['label' => 'scorer off'], $c];
        foreach ([1, 4, 16] as $c) $cells[] = [['label' => 'scorer on (884 phrases)', 'scorer' => true], $c];
        $cells[] = [['label' => 'scorer off, 8 workers (deploy pool size)', 'workers' => 8], 16];
        foreach ([1, 4, 16] as $c) $cells[] = [['label' => 'scorer off, trivial sendmail', 'sendmail' => 'light'], $c];
        $tmp = null;
        if (!$this->quick) {
            $tmp = rtrim(sys_get_temp_dir(), '/') . '/kipsend-load-patched-' . bin2hex(random_bytes(3));
            $normal = $this->patchedRoot($tmp, 'normal', fn ($d) => self::replaceOnce("$d/vendor/kip/framework/src/Database.php", "PRAGMA busy_timeout = 5000');", "PRAGMA busy_timeout = 5000');\n            \$this->pdo->exec('PRAGMA synchronous = NORMAL');"));
            $nolog = $this->patchedRoot($tmp, 'nolog', fn ($d) => self::replaceOnce("$d/config.php", "'log_db'  =>", "'log_db_off' =>"));
            foreach ([4, 16] as $c) $cells[] = [['label' => 'scorer off, synchronous=NORMAL (patched copy)', 'root' => $normal], $c];
            foreach ([4, 16] as $c) $cells[] = [['label' => 'scorer off, request log off (patched copy)', 'root' => $nolog], $c];
        }
        try {
            foreach ($cells as [$cfg, $c]) {
                $r = $this->cell($cfg, $c, $total);
                fwrite(STDERR, sprintf("  %-46s c=%-2d %7.1f req/s\n", $cfg['label'], $c, $r['rps']));
                $rows[] = $r;
            }
        } finally {
            if ($tmp !== null) exec('rm -rf ' . escapeshellarg($tmp));
        }
        $t = array_map(function ($r) {
            $ok = $r['statuses'][202] ?? 0;
            $other = array_sum($r['statuses']) - $ok;
            return [$r['label'], $r['c'], $r['workers'], $r['rps'], $r['lat']['p50'], $r['lat']['p95'], $r['lat']['p99'], $r['lat']['max'], $ok, $other, $r['busy'], $r['phperr'], $r['transport_errors'], $r['spooled']];
        }, $rows);
        $text = Stats::table(['case', 'conc', 'workers', 'req/s', 'p50 ms', 'p95 ms', 'p99 ms', 'max ms', '202', 'other', 'busy', 'php err', 'conn err', 'spooled'], $t);
        return ['rows' => $rows, 'text' => $text . $this->scorerCost()];
    }
}
