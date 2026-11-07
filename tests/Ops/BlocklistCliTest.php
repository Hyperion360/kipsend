<?php // tests/Ops/BlocklistCliTest.php
namespace App\Tests\Ops;
use PHPUnit\Framework\TestCase;

/** bin/kipsend blocklist:status and blocklist:check, run for real against a throwaway data directory. */
final class BlocklistCliTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-bl-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    /** @return array{0:int,1:string} */
    private function kipsend(array $args, array $env = []): array
    {
        $p = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/kipsend', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['KIP_DATA_DIR' => $this->dir, 'PATH' => (string) getenv('PATH')] + $env);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    public function test_status_says_so_before_any_check_and_then_lists_stored_answers(): void
    {
        [$code, $out] = $this->kipsend(['blocklist:status']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('no blocklist check has run yet', $out);

        $pdo = new \PDO('sqlite:' . $this->dir . '/data.sqlite');
        $pdo->exec("INSERT INTO blocklist_checks (zone, listed, return_code, reason, checked_at, first_seen_listed) VALUES ('bl.spamcop.net',1,'127.0.0.2','SpamCop: spam reported from this address','2026-11-07 10:00:00','2026-11-06 09:00:00')");
        $pdo->exec("INSERT INTO blocklist_checks (zone, listed, checked_at) VALUES ('psbl.surriel.com',0,'2026-11-07 10:00:00')");
        $pdo->exec("INSERT INTO blocklist_checks (zone, listed, error, checked_at) VALUES ('dnsbl.dronebl.org',0,'timeout','2026-11-07 10:00:00')");
        [$code, $out] = $this->kipsend(['blocklist:status']);
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^LISTED\s+bl\.spamcop\.net/m', $out);
        $this->assertStringContainsString('since 2026-11-06 09:00:00', $out);
        $this->assertMatchesRegularExpression('/^clear\s+psbl\.surriel\.com/m', $out);
        $this->assertMatchesRegularExpression('/^UNKNOWN\s+dnsbl\.dronebl\.org/m', $out);
        $this->assertLessThan(strpos($out, 'psbl'), strpos($out, 'spamcop'), 'listed zones come first');
    }

    public function test_check_needs_a_server_address_and_the_command_is_in_the_help_line(): void
    {
        [$code, $out] = $this->kipsend(['blocklist:check'], ['KIPSEND_SERVER_IP' => '']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('KIPSEND_SERVER_IP', $out);
        [, $out] = $this->kipsend(['nonsense']);
        $this->assertStringContainsString('blocklist:check', $out);
    }
}
