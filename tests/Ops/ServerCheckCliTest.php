<?php // tests/Ops/ServerCheckCliTest.php
namespace App\Tests\Ops;

use PHPUnit\Framework\TestCase;

/**
 * bin/kipsend server:check and domain:check run for real. deploy/verify.sh reads the first one's
 * exit status, and for both a printed FAIL has to fail the command. DNS and the port 25 socket are
 * replaced in the child process, so nothing leaves the machine.
 */
final class ServerCheckCliTest extends TestCase
{
    private const STUBS = <<<'PHP'
        <?php
        function dns_get_record(string $host, int $type = DNS_ANY): array|false
        {
            if (getenv('STUB_DNS') !== 'good') return [];
            return match ($type) {
                DNS_PTR => [['type' => 'PTR', 'target' => 'mail.sender.test']],
                DNS_A => [['type' => 'A', 'ip' => '192.0.2.10']],
                default => [],
            };
        }
        function stream_socket_client(string $address, &$errno = null, &$errstr = null, ?float $timeout = null)
        {
            return getenv('STUB_PORT25') === 'open' ? fopen('php://memory', 'r') : false;
        }
        PHP;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-sc-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/stubs.php', self::STUBS);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    /** @return array{0:int,1:string} */
    private function serverCheck(string $dns, string $port25, string $provider = 'postfix'): array
    {
        return $this->cli(['server:check'], $dns, $port25, $provider);
    }

    /** @param list<string> $args @param array<string,string> $env @return array{0:int,1:string} */
    private function cli(array $args, string $dns, string $port25 = 'closed', string $provider = 'postfix', array $env = []): array
    {
        $p = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=dns_get_record,stream_socket_client', '-d', 'auto_prepend_file=' . $this->dir . '/stubs.php',
                dirname(__DIR__, 2) . '/bin/kipsend', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            $env + ['KIP_DATA_DIR' => $this->dir, 'PATH' => (string) getenv('PATH'), 'KIPSEND_SERVER_IP' => '192.0.2.10',
                'KIPSEND_HELO_NAME' => 'mail.sender.test', 'KIPSEND_PROVIDER' => $provider, 'STUB_DNS' => $dns, 'STUB_PORT25' => $port25],
        );
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    public function test_a_failing_domain_check_fails_the_command(): void
    {
        [$code, $out] = $this->cli(['domain:add', 'sender.test'], 'empty');
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->cli(['domain:check', 'sender.test'], 'empty');
        $this->assertMatchesRegularExpression('/^FAIL\s/m', $out);
        $this->assertSame(1, $code, $out);
    }

    public function test_both_checks_need_the_server_address_and_name(): void
    {
        foreach (['KIPSEND_SERVER_IP', 'KIPSEND_HELO_NAME'] as $unset) {
            foreach ([['server:check'], ['domain:check', 'sender.test']] as $args) {
                [$code, $out] = $this->cli($args, 'good', env: [$unset => '']);
                $this->assertSame([1, "set KIPSEND_SERVER_IP and KIPSEND_HELO_NAME first\n"], [$code, $out], "$args[0] without $unset");
            }
        }
    }

    public function test_a_printed_fail_fails_the_command(): void
    {
        [$code, $out] = $this->serverCheck('empty', 'closed');
        $this->assertMatchesRegularExpression('/^FAIL\s+ptr/m', $out);
        $this->assertMatchesRegularExpression('/^FAIL\s+port25/m', $out);
        $this->assertSame(1, $code, $out);
    }

    public function test_one_failing_check_is_enough(): void
    {
        [$code, $out] = $this->serverCheck('good', 'closed');
        $this->assertMatchesRegularExpression('/^PASS\s+ptr/m', $out);
        $this->assertMatchesRegularExpression('/^FAIL\s+port25/m', $out);
        $this->assertSame(1, $code, $out);
    }

    public function test_all_passing_checks_succeed(): void
    {
        [$code, $out] = $this->serverCheck('good', 'open');
        $this->assertStringNotContainsString('FAIL', $out);
        $this->assertSame(0, $code, $out);
    }

    public function test_a_relay_server_with_port_25_blocked_succeeds(): void
    {
        foreach (['ses', 'acs'] as $provider) {
            [$code, $out] = $this->serverCheck('good', 'closed', $provider);
            $this->assertMatchesRegularExpression('/^PASS\s+port25\s+Not needed/m', $out, $provider);
            $this->assertSame(0, $code, $out);
        }
    }
}
