<?php // app/src/Mail/Bounce/LogTailer.php
namespace App\Mail\Bounce;
use App\Ops\Settings;
use Kip\Database;

/**
 * Follows a Postfix log file and feeds new lines to the LogProcessor. The
 * resume point (inode and byte offset) is stored by the processor in the same
 * transaction as the events, so a restart neither skips nor repeats a line.
 * No database transaction is open between steps, so sleeping holds no lock.
 */
final class LogTailer
{
    private const LINE_CAP = 65536;
    /** Lines per transaction. Each batch holds the write lock, so a backlog is applied in small steps and API sends slip in between. */
    public const BATCH_LINES = 500;
    /** Rest between full batches while catching up, so a backlog does not hog the write lock. */
    public const DEFAULT_BATCH_PAUSE_MS = 50;
    /** Setting: when the reader last reached the end of the log. The Reconciler judges nothing newer. */
    public const CAUGHT_UP_KEY = 'log_reader_caught_up_at';
    private const NOTE_EVERY_SECONDS = 60;

    private \Closure $pause;
    private \Closure $clock;
    private int $notedAt = 0;

    public function __construct(
        private string $path,
        private Database $db,
        private LogProcessor $processor,
        private LogParser $parser,
        private int $batchLines = self::BATCH_LINES,
        private int $batchPauseMs = self::DEFAULT_BATCH_PAUSE_MS,
        ?callable $pause = null,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : time(...);
        $this->pause = $pause !== null ? \Closure::fromCallable($pause) : static function (int $ms): void { usleep($ms * 1000); };
    }

    /**
     * Applies up to one batch of complete lines. Returns how many it consumed,
     * so 0 means "caught up, wait".
     */
    public function step(): int
    {
        $began = ($this->clock)();
        clearstatcache(true, $this->path);
        $stat = @stat($this->path);
        if ($stat === false) return 0;
        $inode = (int) $stat['ino'];
        $size = (int) $stat['size'];
        $lines = $this->consume($inode, $size);
        $this->noteCaughtUp($began, $inode, $size);
        return $lines;
    }

    /** Records that everything the log held when this step began has been applied. */
    private function noteCaughtUp(int $at, int $inode, int $size): void
    {
        if ($at - $this->notedAt < self::NOTE_EVERY_SECONDS) return;
        $saved = $this->saved();
        if ($saved === null || (int) $saved['inode'] !== $inode || (int) $saved['offset'] < $size) return;
        (new Settings($this->db))->set(self::CAUGHT_UP_KEY, (string) $at);
        $this->notedAt = $at;
    }

    /** The resume point the processor stored, or null before the first line. */
    private function saved(): ?array
    {
        return $this->db->one('SELECT inode, offset FROM log_offsets WHERE path = ?', [$this->path]);
    }

    private function consume(int $inode, int $size): int
    {
        $saved = $this->saved();
        if ($saved === null) return $this->readFrom($this->path, $inode, 0);
        $savedInode = (int) $saved['inode'];
        $offset = (int) $saved['offset'];

        if ($savedInode === $inode && $size >= $offset) return $this->readFrom($this->path, $inode, $offset);

        if ($savedInode !== $inode) {
            // Rotated. Finish the old file first (logrotate leaves it as ".1") so its last lines are not lost.
            $old = $this->path . '.1';
            $oldStat = @stat($old);
            if ($oldStat !== false && (int) $oldStat['ino'] === $savedInode && (int) $oldStat['size'] > $offset) {
                $n = $this->readFrom($old, $savedInode, $offset, $this->path);
                if ($n > 0) return $n;
            }
        }
        // New file after rotation, or the same file truncated: start at the top.
        $n = $this->readFrom($this->path, $inode, 0);
        if ($n === 0) $this->processor->process([], ['path' => $this->path, 'inode' => $inode, 'offset' => 0]);
        return $n;
    }

    /**
     * Runs until $stop returns true, or, with $once, until the file is read to the end.
     *
     * @param callable():bool $stop checked between steps
     * @param callable(int):void $sleep seconds to wait when idle
     */
    public function run(bool $once, callable $stop, callable $sleep): void
    {
        while (!$stop()) {
            $n = $this->step();
            if ($n > 0) {
                // A full batch means more is probably waiting; a short one means we reached the end.
                if ($n >= $this->batchLines && $this->batchPauseMs > 0) ($this->pause)($this->batchPauseMs);
                continue;
            }
            if ($once) return;
            $sleep(1);
        }
    }

    /** @param string $key the log_offsets path to record progress under */
    private function readFrom(string $file, int $inode, int $offset, ?string $key = null): int
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) return 0;
        try {
            fseek($fh, $offset);
            $events = [];
            $lines = 0;
            $pos = $offset;
            while ($lines < $this->batchLines && ($line = fgets($fh, self::LINE_CAP)) !== false) {
                // A line with no newline is still being written; leave it for the next step.
                if (!str_ends_with($line, "\n") && strlen($line) < self::LINE_CAP - 1) break;
                $pos += strlen($line);
                $lines++;
                array_push($events, ...$this->parser->parse($line));
            }
        } finally {
            fclose($fh);
        }
        if ($lines === 0) return 0;
        $this->processor->process($events, ['path' => $key ?? $this->path, 'inode' => $inode, 'offset' => $pos]);
        return $lines;
    }
}
