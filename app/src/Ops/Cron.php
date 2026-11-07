<?php // app/src/Ops/Cron.php
namespace App\Ops;

/**
 * Runs the jobs of one scheduled task, one after another, and writes one line
 * per job. A job that throws is recorded and alerted on; the rest still run.
 * The same job succeeding later clears its alert.
 */
final class Cron
{
    /**
     * @param array<string, array<string, callable(): ?string>> $tasks task => job name => job (returns a short note or null)
     * @param \Closure(string): void $out receives each log line
     */
    public function __construct(private array $tasks, private ?Alerts $alerts, private \Closure $out) {}

    /** @return int 0 when every job passed, 1 when any failed, 2 for an unknown task */
    public function run(string $task): int
    {
        if (!isset($this->tasks[$task])) {
            ($this->out)("unknown task '$task' (use: " . implode(', ', array_keys($this->tasks)) . ')');
            return 2;
        }
        $failed = 0;
        foreach ($this->tasks[$task] as $name => $job) {
            $began = microtime(true);
            try {
                $note = $job();
                ($this->out)(sprintf('%s %s ok %.2fs%s', $task, $name, microtime(true) - $began, $note !== null && $note !== '' ? " ($note)" : ''));
                $this->tell($name, Alerts::OK, '');
            } catch (\Throwable $e) {
                $failed++;
                $msg = str_replace(["\r", "\n"], ' ', $e->getMessage());
                ($this->out)(sprintf('%s %s failed %.2fs (%s: %s)', $task, $name, microtime(true) - $began, (new \ReflectionClass($e))->getShortName(), $msg));
                $this->tell($name, Alerts::FAIL, "The scheduled job '$name' failed: $msg\nIt runs again on its next schedule. Check the log for the line starting '$task $name'.");
            }
        }
        return $failed > 0 ? 1 : 0;
    }

    private function tell(string $name, string $state, string $detail): void
    {
        if ($this->alerts === null) return;
        try {
            $this->alerts->report("job:$name", $state, "Scheduled job $name", $detail);
        } catch (\Throwable $e) {
            // The alert layer failing must not stop the other jobs.
            ($this->out)("alerts failed ($name): " . str_replace("\n", ' ', $e->getMessage()));
        }
    }
}
