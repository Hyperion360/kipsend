<?php // tests/Ops/ShellEdgeCasesTest.php
namespace App\Tests\Ops;
use App\Ops\Shell;
use PHPUnit\Framework\TestCase;

/** The process runner, driven only by PHP itself and harmless built-ins. Nothing here reaches the network or mail. */
final class ShellEdgeCasesTest extends TestCase
{
    private function php(string $code, int $timeout = 10): array
    {
        return Shell::run([PHP_BINARY, '-r', $code], $timeout);
    }

    public function test_a_missing_program_is_code_minus_one_with_the_base_name_only(): void
    {
        $r = Shell::run(['/definitely/not/here/kipsend-nothing']);
        $this->assertSame(-1, $r['code']);
        $this->assertSame('could not start kipsend-nothing', $r['out'], 'the full path is not leaked');
    }

    public function test_exit_codes_come_through_exactly(): void
    {
        foreach ([0, 1, 2, 42, 255] as $code) {
            $this->assertSame($code, $this->php("exit($code);")['code'], (string) $code);
        }
    }

    public function test_stdout_and_stderr_are_joined_with_one_newline_only_when_both_exist(): void
    {
        $this->assertSame('out', $this->php('fwrite(STDOUT, "out");')['out']);
        $this->assertSame('err', $this->php('fwrite(STDERR, "err");')['out']);
        $this->assertSame("out\nerr", $this->php('fwrite(STDOUT, "out"); fwrite(STDERR, "err");')['out']);
        $this->assertSame('', $this->php('')['out']);
    }

    public function test_arguments_are_never_read_by_a_shell(): void
    {
        $evil = '$(echo pwned); `echo pwned` | cat > /dev/null && "quoted" \'single\' *';
        $r = Shell::run([PHP_BINARY, '-r', 'echo $argv[1];', '--', $evil]);
        $this->assertSame($evil, $r['out']);
        $this->assertSame(0, $r['code']);
    }

    public function test_unicode_and_empty_arguments_survive(): void
    {
        $r = Shell::run([PHP_BINARY, '-r', 'echo json_encode(array_slice($argv, 1));', '--', 'Zoë 日本', '']);
        $this->assertSame(['Zoë 日本', ''], json_decode($r['out'], true));
    }

    public function test_output_larger_than_a_pipe_buffer_is_read_completely_without_deadlock(): void
    {
        $r = $this->php('fwrite(STDOUT, str_repeat("a", 300000)); fwrite(STDERR, str_repeat("b", 300000));');
        $this->assertSame(0, $r['code']);
        $this->assertSame(300000 + 1 + 300000, strlen($r['out']));
    }

    public function test_a_child_that_reads_stdin_sees_end_of_input_at_once(): void
    {
        $r = $this->php('echo "[" . stream_get_contents(STDIN) . "]";', 5);
        $this->assertSame('[]', $r['out']);
    }

    public function test_a_program_that_outlives_the_limit_is_killed_and_reported(): void
    {
        $start = microtime(true);
        $r = $this->php('sleep(30);', 1);
        $this->assertSame(-1, $r['code']);
        $this->assertStringContainsString('did not finish in 1 seconds', $r['out']);
        $this->assertLessThan(5, microtime(true) - $start, 'the child was stopped, not waited for');
    }

    public function test_a_signalled_child_does_not_report_success(): void
    {
        $r = $this->php('posix_kill(getmypid(), 9);');
        $this->assertNotSame(0, $r['code']);
    }

    public function test_true_and_false_builtins(): void
    {
        $this->assertSame(['code' => 0, 'out' => ''], Shell::run(['true']));
        $this->assertSame(['code' => 1, 'out' => ''], Shell::run(['false']));
    }
}
