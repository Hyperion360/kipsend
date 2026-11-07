<?php // app/src/Ops/QueueSize.php
namespace App\Ops;

/**
 * How many messages wait in the Postfix queue. It asks `postqueue -j` (one JSON
 * object per queued message) and counts lines. Anything that goes wrong,
 * including a missing binary, a timeout or odd output, gives null ("unknown"):
 * a health page must never fail because the queue could not be read.
 */
final class QueueSize
{
    /** @param \Closure(list<string>):array{code:int,out:string}|null $shell a test double for Shell::run */
    public function __construct(private string $binary = 'postqueue', private ?\Closure $shell = null) {}

    public function count(): ?int
    {
        try {
            $r = ($this->shell ?? Shell::run(...))([$this->binary, '-j']);
        } catch (\Throwable) {
            return null;
        }
        if ($r['code'] !== 0) return null;
        $n = 0;
        foreach (explode("\n", $r['out']) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            // A line that is not a JSON object means this is not the output we expect.
            if ($line[0] !== '{' || json_decode($line, true) === null) return null;
            $n++;
        }
        return $n;
    }
}
