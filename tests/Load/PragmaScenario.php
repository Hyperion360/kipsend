<?php // tests/Load/PragmaScenario.php
namespace App\Tests\Load;

/** What the SQLite settings cost and buy, measured on a plain table with child processes as writers. */
final class PragmaScenario
{
    public function __construct(private bool $quick) {}

    private const WORKER = <<<'PHP'
        [, $path, $sync, $busy, $mode, $n, $journal] = $argv;
        $pdo = new PDO("sqlite:$path", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("PRAGMA journal_mode = $journal"); $pdo->exec("PRAGMA synchronous = $sync"); $pdo->exec("PRAGMA busy_timeout = $busy");
        $ok = $busy_errs = $other = 0; $t = microtime(true); $lat = [];
        for ($i = 0; $i < (int) $n; $i++) {
            $s = microtime(true);
            try {
                if ($mode === 'auto') { $pdo->exec("INSERT INTO t (v) VALUES ('x')"); }
                else {
                    $pdo->exec($mode === 'immediate' ? 'BEGIN IMMEDIATE' : 'BEGIN');
                    $pdo->query('SELECT COUNT(*) FROM t WHERE v = \'x\'')->fetchColumn();   // read first, then write: the upgrade case
                    $pdo->exec("INSERT INTO t (v) VALUES ('x')");
                    $pdo->exec('COMMIT');
                }
                $ok++; $lat[] = microtime(true) - $s;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->exec('ROLLBACK');
                if (stripos($e->getMessage(), 'locked') !== false || stripos($e->getMessage(), 'busy') !== false) $busy_errs++; else $other++;
            }
        }
        sort($lat);
        echo json_encode(['ok' => $ok, 'busy' => $busy_errs, 'other' => $other, 'secs' => microtime(true) - $t, 'p99' => $lat ? $lat[(int) (0.99 * (count($lat) - 1))] * 1000 : 0, 'max' => $lat ? end($lat) * 1000 : 0]);
        PHP;

    /** @return array<string,mixed> */
    private function cell(string $dir, string $journal, string $sync, int $busy, string $mode, int $procs, int $n): array
    {
        $path = "$dir/p-" . bin2hex(random_bytes(3)) . '.sqlite';
        $pdo = new \PDO("sqlite:$path");
        $pdo->exec("PRAGMA journal_mode = $journal");
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
        unset($pdo);
        $t = microtime(true);
        $ps = [];
        for ($i = 0; $i < $procs; $i++) {
            $ps[] = proc_open([PHP_BINARY, '-r', self::WORKER, '--', $path, $sync, (string) $busy, $mode, (string) $n, $journal], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $pp[$i] = $pipes;
        }
        $ok = $busyErrs = $other = 0; $p99 = $max = 0.0;
        foreach ($ps as $i => $p) {
            $r = json_decode((string) stream_get_contents($pp[$i][1]), true) ?: ['ok' => 0, 'busy' => 0, 'other' => $n];
            proc_close($p);
            $ok += $r['ok']; $busyErrs += $r['busy']; $other += $r['other']; $p99 = max($p99, $r['p99']); $max = max($max, $r['max']);
        }
        $secs = microtime(true) - $t;
        foreach (glob("$path*") as $f) @unlink($f);
        return ['journal' => $journal, 'sync' => $sync, 'busy_ms' => $busy, 'mode' => $mode, 'procs' => $procs, 'ok' => $ok, 'busy_errors' => $busyErrs, 'other' => $other, 'tps' => $ok / max($secs, 1e-9), 'p99' => $p99, 'max' => $max];
    }

    /** @return array{text:string,rows:list<array<string,mixed>>} */
    public function run(): array
    {
        $dir = rtrim(sys_get_temp_dir(), '/') . '/kipsend-load-pragma-' . bin2hex(random_bytes(3));
        mkdir($dir);
        $n = $this->quick ? 100 : 500;
        $rows = [];
        try {
            // Commit cost, one writer: journal mode and synchronous level.
            foreach ([['DELETE', 'FULL'], ['WAL', 'FULL'], ['WAL', 'NORMAL']] as [$j, $s]) $rows[] = $this->cell($dir, $j, $s, 5000, 'auto', 1, $n * 2);
            // Four writers at once on the shipped setting, with and without a busy wait.
            foreach ([0, 5000] as $b) $rows[] = $this->cell($dir, 'WAL', 'FULL', $b, 'auto', 4, $n);
            // Read-then-write transactions: a plain BEGIN against BEGIN IMMEDIATE.
            foreach (['deferred', 'immediate'] as $m) $rows[] = $this->cell($dir, 'WAL', 'FULL', 5000, $m, 4, $n);
            foreach (['deferred', 'immediate'] as $m) $rows[] = $this->cell($dir, 'WAL', 'NORMAL', 5000, $m, 4, $n);
        } finally {
            foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
            @rmdir($dir);
        }
        $t = array_map(fn ($r) => [$r['journal'], $r['sync'], $r['busy_ms'], $r['mode'], $r['procs'], $r['tps'], $r['ok'], $r['busy_errors'], $r['other'], $r['p99'], $r['max']], $rows);
        return ['text' => Stats::table(['journal', 'synchronous', 'busy_timeout ms', 'transaction', 'writers', 'commits/s', 'committed', 'busy errors', 'other errors', 'p99 ms', 'max ms'], $t), 'rows' => $rows];
    }
}
