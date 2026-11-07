<?php // app/src/Ops/Shell.php
namespace App\Ops;

/**
 * Runs one external program and returns its exit code and output. The argument
 * list goes straight to proc_open, so no shell ever sees it. Callers that need a
 * test double take a Closure with the same signature as run().
 */
final class Shell
{
    /**
     * @param list<string> $argv program first
     * @return array{code:int,out:string} code -1 means the program could not be started or timed out
     */
    public static function run(array $argv, int $timeoutSeconds = 10): array
    {
        $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) return ['code' => -1, 'out' => 'could not start ' . basename($argv[0])];
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $deadline = microtime(true) + $timeoutSeconds;
        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $st = proc_get_status($proc);
            if (!$st['running']) break;
            if (microtime(true) > $deadline) {
                proc_terminate($proc, 9);
                proc_close($proc);
                return ['code' => -1, 'out' => basename($argv[0]) . ' did not finish in ' . $timeoutSeconds . ' seconds'];
            }
            usleep(20000);
        }
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        // The exit code is only reported once, by the status call that saw the child stop; proc_close would say -1.
        $code = (int) $st['exitcode'];
        return ['code' => $code, 'out' => $out . ($err !== '' ? ($out !== '' ? "\n" : '') . $err : '')];
    }
}
