<?php // tests/Support/LoopbackServer.php
namespace App\Tests\Support;

/** A throwaway PHP built-in server bound to 127.0.0.1 only, for the few tests that need a real socket. Nothing leaves the machine. */
final class LoopbackServer
{
    /** @var resource */
    private $proc;
    private string $stateFile;
    public readonly int $port;

    public function __construct()
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->stateFile = sys_get_temp_dir() . '/kipsend-loop-' . bin2hex(random_bytes(4)) . '.json';
        $this->proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $this->port, dirname(__DIR__) . '/fixtures/loopback-router.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['LOOPBACK_STATE' => $this->stateFile] + getenv());
        // The server announces itself on stderr once it is listening; the read blocks until then.
        fgets($pipes[2]);
    }

    public function url(string $path = '/'): string
    {
        return 'http://127.0.0.1:' . $this->port . $path;
    }

    /** @param array<string,mixed> $state canned answers: token, token_status, user, user_status */
    public function with(array $state): void
    {
        file_put_contents($this->stateFile, json_encode($state));
    }

    public function stop(): void
    {
        proc_terminate($this->proc, 9);
        proc_close($this->proc);
        @unlink($this->stateFile);
    }
}
