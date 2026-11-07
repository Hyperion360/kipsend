<?php // tests/Bounce/BinTest.php
namespace App\Tests\Bounce;
use PHPUnit\Framework\TestCase;

/** The two executables, run for real against a throwaway data directory. */
final class BinTest extends TestCase
{
    private string $dir;
    private string $php;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-bin-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->php = PHP_BINARY;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) unlink($f);
        rmdir($this->dir);
    }

    /** @return array{0:int,1:string} */
    private function exec(string $script, array $args, string $stdin = ''): array
    {
        $cmd = array_merge([$this->php, dirname(__DIR__, 2) . "/bin/$script"], $args);
        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['KIP_DATA_DIR' => $this->dir, 'PATH' => getenv('PATH')]);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    private function db(): \PDO { return new \PDO('sqlite:' . $this->dir . '/data.sqlite'); }

    public function test_suppress_sync_writes_the_table_and_skips_postmap_when_unconfigured(): void
    {
        [$code, $out] = $this->exec('kipsend', ['key:create', 'x']); // creates the schema in the throwaway directory
        $this->db()->exec("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('a@dest.test','manual','t','2026-01-01 00:00:00')");
        [$code, $out] = $this->exec('kipsend', ['suppress:sync']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('postmap skipped', $out);
        $this->assertStringContainsString('a@dest.test REJECT 5.7.1 Recipient suppressed by policy', (string) file_get_contents($this->dir . '/postfix/kipsend-suppressed'));
        array_map('unlink', glob($this->dir . '/postfix/*') ?: []);
        @rmdir($this->dir . '/postfix');
    }

    public function test_logd_once_processes_the_fixture_and_exits_zero(): void
    {
        [$code, $out] = $this->exec('kipsend-logd', ['--once', __DIR__ . '/../fixtures/postfix-mail.log']);
        $this->assertSame(0, $code, $out);
        $this->assertSame(1, (int) $this->db()->query('SELECT COUNT(*) FROM log_offsets')->fetchColumn());
        $this->assertSame(filesize(__DIR__ . '/../fixtures/postfix-mail.log'), (int) $this->db()->query('SELECT offset FROM log_offsets')->fetchColumn());
    }

    public function test_logd_rejects_unknown_options(): void
    {
        [$code] = $this->exec('kipsend-logd', ['--bogus']);
        $this->assertSame(2, $code);
    }

    public function test_logd_exits_cleanly_on_sigterm(): void
    {
        if (!function_exists('pcntl_signal')) $this->markTestSkipped('pcntl not available');
        $log = $this->dir . '/idle.log';
        touch($log);
        $p = proc_open([$this->php, dirname(__DIR__, 2) . '/bin/kipsend-logd', $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['KIP_DATA_DIR' => $this->dir, 'PATH' => getenv('PATH')]);
        usleep(1_500_000);
        proc_terminate($p, SIGTERM);
        $deadline = microtime(true) + 5;
        do {
            $status = proc_get_status($p);
            if (!$status['running']) break;
            usleep(100_000);
        } while (microtime(true) < $deadline);
        $this->assertFalse($status['running'], 'daemon did not stop within 5 seconds');
        $this->assertSame(0, $status['exitcode']);
        proc_close($p);
        @unlink($log);
    }

    public function test_ingest_bounce_exits_zero_on_garbage_and_on_a_forged_report(): void
    {
        [$code] = $this->exec('ingest-bounce', ['bounce+msg_000000000000000000000001@bounces.example.com'], "not an email at all\n");
        $this->assertSame(0, $code);
        [$code] = $this->exec('ingest-bounce', [], '');
        $this->assertSame(0, $code);
    }

    public function test_the_pipe_scripts_swallow_an_oversized_message_without_dying(): void
    {
        $big = "Subject: x\n\n" . str_repeat('A', 12_000_000);
        [$code, $out] = $this->exec('ingest-bounce', ['bounce+msg_000000000000000000000001@bounces.example.com'], $big);
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->exec('ingest-unsubscribe', ['unsubscribe+nonsense@bounces.example.com'], $big);
        $this->assertSame(0, $code, $out);
    }

    public function test_a_boundary_bomb_is_survived_inside_the_memory_limit(): void
    {
        $bomb = "Content-Type: multipart/report; report-type=delivery-status; boundary=b\n\n" . str_repeat("--b\n", 1_200_000);
        [$code, $out] = $this->exec('ingest-bounce', ['bounce+msg_000000000000000000000001@bounces.example.com'], $bomb);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('memory', $out);
    }
}
