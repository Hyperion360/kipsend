<?php // app/src/Mail/Sendmail.php
namespace App\Mail;
use App\Support\Text;

/**
 * Hands a finished message to the local MTA's sendmail binary. Postfix then
 * owns the queue, retries and delivery. No shell is involved: the binary and
 * its arguments go straight to proc_open as an array.
 */
final class Sendmail implements Transport
{
    public function __construct(private string $binary) {}

    /** @param list<string> $recipients */
    public function deliver(string $envelopeFrom, array $recipients, string $raw, array $meta = []): ?string
    {
        $cmd = [$this->binary, '-i', '-f', $envelopeFrom, '--', ...$recipients];
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) throw new \RuntimeException('could not start sendmail');
        @fwrite($pipes[0], $raw); // a sendmail that stops reading is reported below, by its exit code
        fclose($pipes[0]);
        $err = trim((string) stream_get_contents($pipes[2]));
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) throw new \RuntimeException('sendmail exited ' . $code . ($err !== '' ? ': ' . Text::clip($err, 300) : ''));
        return null;
    }
}
