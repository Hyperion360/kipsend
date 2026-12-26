<?php // tests/Ops/DomainActivateCliTest.php
namespace App\Tests\Ops;

use PHPUnit\Framework\TestCase;

/** `kipsend domain:activate` lets a domain send, so it has to leave that domain signing. */
final class DomainActivateCliTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-da-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /** @return array{int, string} exit code and everything it printed */
    private function kipsend(string ...$args): array
    {
        $p = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/kipsend', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['KIP_DATA_DIR' => $this->dir, 'KIPSEND_DKIM_DIR' => $this->dir . '/dkim', 'PATH' => (string) getenv('PATH')],
        );
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    public function test_activating_by_hand_switches_the_waiting_dkim_key_on(): void
    {
        $this->kipsend('domain:add', 'example.test');
        $this->kipsend('dkim:generate', 'example.test', 'ks202611');

        [$code, $out] = $this->kipsend('domain:activate', 'example.test');

        $this->assertSame(0, $code, $out);
        $this->assertSame("*@example.test ks202611._domainkey.example.test\n", file_get_contents($this->dir . '/dkim/SigningTable'));
    }

    public function test_a_domain_with_no_key_is_refused_and_told_how_to_make_one(): void
    {
        $this->kipsend('domain:add', 'example.test');

        [$code, $out] = $this->kipsend('domain:activate', 'example.test');

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('kipsend dkim:generate example.test', $out);
        $this->assertStringNotContainsString('activated example.test', $out);
    }

    public function test_a_trailing_dot_names_the_same_domain(): void
    {
        [, $added] = $this->kipsend('domain:add', 'example.test.');
        $this->assertStringContainsString('added example.test (', $added);
        $this->kipsend('dkim:generate', 'example.test', 'ks202611');

        [$code, $out] = $this->kipsend('domain:activate', 'example.test.');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("activated example.test\n", $out);
    }
}
