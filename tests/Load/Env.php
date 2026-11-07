<?php // tests/Load/Env.php
namespace App\Tests\Load;

use App\Mail\ApiKeys;
use App\Ops\WarmUp;
use Kip\{App, Database};
use Kip\Migrations\Migrator;

/**
 * One throw-away data directory plus the helpers every scenario needs: a migrated
 * database, a seeded sender, child processes, and cleanup. Nothing here touches
 * the network: mail goes to a spool directory, DNS answers come from dns_cache.
 */
final class Env
{
    public const RECIPIENT_DOMAIN = 'dest.test';

    public string $dir;
    public ?App $app = null;
    public string $spool;
    /** @var list<resource> */
    private array $procs = [];
    /** @var list<string> */
    private array $ports = [];

    public function __construct(public readonly string $root, public readonly string $php, string $label = 'run')
    {
        $this->dir = rtrim(sys_get_temp_dir(), '/') . '/kipsend-load-' . $label . '-' . bin2hex(random_bytes(4));
        $this->spool = $this->dir . '/spool';
        mkdir($this->spool, 0777, true);
    }

    /** @return array<string,string> */
    public function vars(array $more = []): array
    {
        return $more + [
            'KIP_DATA_DIR' => $this->dir, 'KIP_ENV' => 'prod',
            'KIPSEND_SENDMAIL' => $this->root . '/bin/fake-sendmail', 'KIPSEND_SPOOL' => $this->spool,
            'KIPSEND_SERVER_IP' => '', 'KIPSEND_HELO_NAME' => '', // unset so DNS and blocklist jobs skip themselves
        ];
    }

    /** An App wired as public/index.php wires it. $over replaces config keys (the plan check uses env=dev, which has no page cache). */
    public function makeApp(array $over = []): App
    {
        foreach ($this->vars() as $k => $v) putenv("$k=$v");
        $config = $over + require $this->root . '/config.php';
        $app = new App($config + ['views' => $config['app_dir'] . '/views']);
        $app->container->instance(\App\Mail\Sendmail::class, new \App\Mail\Sendmail($config['kipsend']['sendmail']));
        $app->container->instance(\App\Ops\Services::class, new \App\Ops\Services($app->container->make(Database::class), $config));
        return $app;
    }

    /** Boots the app in this process against the data directory and runs every migration. */
    public function boot(): Database
    {
        $this->app = $app = $this->makeApp();
        $db = $app->container->make(Database::class);
        (new Migrator($db, $this->root . '/app/migrations'))->migrate();
        return $db;
    }

    /** A sender that can send at volume: active domains, a huge daily limit, warm-up off, DNS verdicts cached. */
    public function seedSender(Database $db, string $spamPolicy = 'off', int $domains = 1): string
    {
        $now = gmdate('Y-m-d H:i:s');
        for ($i = 1; $i <= $domains; $i++) {
            $name = $i === 1 ? 'loadtest.example' : "d$i.loadtest.example";
            $db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES (?,?,'active',?)", [$name, "bounces.$name", $now]);
        }
        $key = (new ApiKeys($db))->create('load', null, 1_000_000_000, $spamPolicy);
        (new WarmUp($db))->off();
        $this->stampDns($db);
        return $key;
    }

    /** Fresh verdicts for the recipient domains (valid for an hour), so a send never does a live lookup. */
    public function stampDns(Database $db, int $domains = 200): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $db->begin();
        for ($i = 0; $i < $domains; $i++) {
            $db->query("INSERT INTO dns_cache (name, result, checked_at) VALUES (?, 'valid', ?) ON CONFLICT(name) DO UPDATE SET result = 'valid', checked_at = excluded.checked_at", ["dest$i.test", $now]);
        }
        $db->query("INSERT INTO dns_cache (name, result, checked_at) VALUES (?, 'valid', ?) ON CONFLICT(name) DO UPDATE SET result = 'valid', checked_at = excluded.checked_at", [self::RECIPIENT_DOMAIN, $now]);
        $db->commit();
    }

    /** Starts `php -S` on a loopback port. workers > 1 uses the built-in prefork pool. */
    public function serve(int $port, int $workers = 1, array $vars = [], string $docroot = 'public', array $ini = [], ?string $router = null): void
    {
        $this->ports[] = (string) $port;
        $cmd = [$this->php, '-d', 'opcache.enable_cli=1', '-d', 'opcache.enable=1', '-d', 'opcache.validate_timestamps=0', '-d', 'display_errors=0', '-d', 'log_errors=1'];
        foreach ($ini as $k => $v) array_push($cmd, '-d', "$k=$v");
        array_push($cmd, '-S', "127.0.0.1:$port", '-t', $this->root . '/' . $docroot);
        if ($router !== null) $cmd[] = $router;
        else $cmd[] = $this->root . '/public/index.php';
        $env = $vars + $this->vars();
        if ($workers > 1) $env['PHP_CLI_SERVER_WORKERS'] = (string) $workers;
        $env += ['PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
        $log = $this->dir . "/server-$port.log";
        $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $this->root, $env);
        if (!is_resource($p)) throw new \RuntimeException('could not start php -S');
        $this->procs[] = $p;
        for ($i = 0; $i < 100; $i++) {
            $s = @fsockopen('127.0.0.1', $port, $e, $m, 0.2);
            if ($s) { fclose($s); return; }
            usleep(100_000);
        }
        throw new \RuntimeException("server on $port did not start; see $log");
    }

    /** Stops every server this Env started, workers included. */
    public function stopServers(): void
    {
        foreach ($this->procs as $p) { @proc_terminate($p); @proc_close($p); }
        $this->procs = [];
        foreach ($this->ports as $port) {
            // Prefork workers are children of the master; sweep anything still bound to the port.
            exec('lsof -t -iTCP:' . escapeshellarg($port) . ' -sTCP:LISTEN 2>/dev/null', $pids);
            foreach ($pids as $pid) @posix_kill((int) $pid, SIGKILL);
            $pids = [];
        }
        $this->ports = [];
        usleep(200_000);
    }

    /** @return int count of lines in the server log matching a pattern (busy errors, fatals) */
    public function logCount(int $port, string $regex): int
    {
        $f = $this->dir . "/server-$port.log";
        if (!is_file($f)) return 0;
        $n = 0;
        $h = fopen($f, 'rb');
        while (($l = fgets($h)) !== false) if (preg_match($regex, $l)) $n++;
        fclose($h);
        return $n;
    }

    /** Runs a command to completion under /usr/bin/time for peak memory. @return array{code:int,out:string,err:string,secs:float,rss_mb:?float} */
    public function run(array $cmd, array $vars = []): array
    {
        $mac = PHP_OS_FAMILY === 'Darwin';
        $timed = [$mac ? '/usr/bin/time' : '/usr/bin/time', $mac ? '-l' : '-v', ...$cmd];
        $t = microtime(true);
        $p = proc_open($timed, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $vars + $this->vars() + ['PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($p);
        $rss = null;
        if (preg_match('/^\s*(\d+)\s+maximum resident set size/m', $err, $m)) $rss = (int) $m[1] / 1048576;          // macOS: bytes
        elseif (preg_match('/Maximum resident set size \(kbytes\): (\d+)/', $err, $m)) $rss = (int) $m[1] / 1024;       // Linux: KB
        return ['code' => $code, 'out' => $out, 'err' => $err, 'secs' => microtime(true) - $t, 'rss_mb' => $rss];
    }

    /** Main database plus its write-ahead log, in MB. */
    public function dbMb(): float
    {
        $b = 0;
        foreach (['data.sqlite', 'data.sqlite-wal'] as $f) $b += is_file("$this->dir/$f") ? filesize("$this->dir/$f") : 0;
        return $b / 1048576;
    }

    public function walMb(): float
    {
        return is_file("$this->dir/data.sqlite-wal") ? filesize("$this->dir/data.sqlite-wal") / 1048576 : 0.0;
    }

    public function cleanup(): void
    {
        $this->stopServers();
        if (!is_dir($this->dir) || !str_contains($this->dir, 'kipsend-load-')) return;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }
}
