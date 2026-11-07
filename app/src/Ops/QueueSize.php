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
    /** A reading is reused this long: the settings page asks on every view and spawning postqueue costs milliseconds. */
    public const CACHE_SECONDS = 60;
    private const CACHE_KEY = 'queue_size';

    /**
     * @param \Closure(list<string>):array{code:int,out:string}|null $shell a test double for Shell::run
     * @param ?Settings $cache where the last reading is kept (the settings table); null reads fresh every time
     * @param ?\Closure $clock () => unix time
     */
    public function __construct(private string $binary = 'postqueue', private ?\Closure $shell = null, private ?Settings $cache = null, private ?\Closure $clock = null) {}

    /** The settings key holding the last reading, for callers that already load every setting in their own query. */
    public const KEY = self::CACHE_KEY;

    /**
     * @param ?string $stored the value of the KEY setting when the caller already has it (saves a query); with
     *        $storedKnown false the cache is asked itself
     */
    public function count(?string $stored = null, bool $storedKnown = false): ?int
    {
        $now = ($this->clock ?? time(...))();
        if ($this->cache !== null) {
            // Stored as "<count>@<unix time>". Only good readings are kept, so an outage is retried at once.
            $hit = explode('@', (string) ($storedKnown ? $stored : $this->cache->get(self::CACHE_KEY)));
            if (count($hit) === 2 && ctype_digit($hit[0]) && ctype_digit($hit[1]) && $now - (int) $hit[1] < self::CACHE_SECONDS && $now >= (int) $hit[1]) return (int) $hit[0];
        }
        $n = $this->read();
        if ($n !== null) $this->cache?->set(self::CACHE_KEY, $n . '@' . $now, $now);
        return $n;
    }

    private function read(): ?int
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
