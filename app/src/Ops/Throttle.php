<?php // app/src/Ops/Throttle.php
namespace App\Ops;
use Kip\Database;

/**
 * Slows delivery to a big mailbox provider when it starts pushing back.
 * Each hour we look at how many delivery attempts to a provider group were
 * deferred with a 421 or a 4.7.x code (the "slow down" and "reputation" codes).
 * Too many steps that group down one level; a long clean stretch steps it
 * back up. The result is written as Postfix settings. We never reload Postfix:
 * the deploy script owns that.
 */
final class Throttle
{
    /** group => domains */
    public const GROUPS = [
        'google' => ['gmail.com', 'googlemail.com'],
        'microsoft' => ['outlook.com', 'hotmail.com', 'live.com', 'msn.com'],
        'yahoo' => ['yahoo.com', 'ymail.com', 'aol.com'],
    ];
    /** level => [connections at once, seconds between deliveries] */
    public const LEVELS = [[4, 0], [2, 0], [1, 0], [1, 300]];
    private const BAD_SHARE = 0.20;
    private const MIN_ATTEMPTS = 20;
    private const CLEAN_RUNS_TO_STEP_UP = 6;

    private Settings $settings;
    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(private Database $db, private Alerts $alerts, private ?string $postfixDir, ?callable $clock = null, private bool $relay = false)
    {
        $this->settings = new Settings($db);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : time(...);
    }

    /** @return array{groups:array<string,array{level:int,clean:int,attempts:int,deferred:int,change:string}>,written:bool} */
    public function run(): array
    {
        // Relay mode records no per-attempt delivery events (the provider owns pacing), so there is nothing to measure.
        if ($this->relay) return ['groups' => [], 'written' => false];
        $since = gmdate('Y-m-d H:i:s', ($this->clock)() - 3600);
        $report = [];
        foreach (self::GROUPS as $group => $domains) {
            $state = $this->state($group);
            [$attempts, $deferred] = $this->measure($domains, $since);
            $bad = $attempts >= self::MIN_ATTEMPTS && $deferred / $attempts > self::BAD_SHARE;
            $change = 'none';
            $before = $state['level'];
            if ($bad) {
                $state['clean'] = 0;
                if ($state['level'] < count(self::LEVELS) - 1) { $state['level']++; $change = 'down'; }
            } else {
                $state['clean']++;
                if ($state['level'] > 0 && $state['clean'] >= self::CLEAN_RUNS_TO_STEP_UP) { $state['level']--; $state['clean'] = 0; $change = 'up'; }
            }
            $this->settings->set("throttle:$group", json_encode($state, JSON_THROW_ON_ERROR), ($this->clock)());
            $report[$group] = $state + ['attempts' => $attempts, 'deferred' => $deferred, 'change' => $change];
            $this->alert($group, $state['level'], $before, $change, $attempts, $deferred);
        }
        return ['groups' => $report, 'written' => $this->write()];
    }

    private function alert(string $group, int $level, int $before, string $change, int $attempts, int $deferred): void
    {
        $name = ucfirst($group);
        [$conn, $delay] = self::LEVELS[$level];
        $how = $delay > 0 ? "$conn connection at a time, one delivery every " . intdiv($delay, 60) . ' minutes' : "$conn connections at a time";
        if ($change === 'down') {
            $this->alerts->report("throttle:$group", Alerts::WARN, "Slowing down mail to $name",
                sprintf("%d of %d delivery attempts to %s in the last hour were told to slow down (421 or 4.7.x).\nSending to them is now limited to %s.\nThis steps back up by itself after %d clean hours. Check recent bounces and the blocklist state if it keeps happening.",
                    $deferred, $attempts, $name, $how, self::CLEAN_RUNS_TO_STEP_UP), true);
        } elseif ($level > 0) {
            $this->alerts->report("throttle:$group", Alerts::WARN, "Slowing down mail to $name", "Sending to $name is limited to $how.");
        } else {
            $this->alerts->report("throttle:$group", Alerts::OK, "Mail to $name", "Sending to $name is back to full speed.");
        }
    }

    /** @return array{0:int,1:int} attempts, deferrals for the slow-down codes */
    private function measure(array $domains, string $since): array
    {
        $like = implode(' OR ', array_fill(0, count($domains), 'recipient LIKE ?'));
        $row = $this->db->one(
            "SELECT COUNT(*) AS attempts,
                    COALESCE(SUM(kind = 'deferred' AND (dsn LIKE '4.7.%' OR smtp_reply LIKE '%421 %' OR smtp_reply LIKE '421%')), 0) AS slow
             FROM message_events WHERE created_at >= ? AND kind IN ('sent', 'deferred', 'bounced') AND ($like)",
            [$since, ...array_map(fn($d) => '%@' . $d, $domains)]
        );
        return [(int) $row['attempts'], (int) $row['slow']];
    }

    /** @return array{level:int,clean:int} */
    private function state(string $group): array
    {
        return self::readState($this->settings->get("throttle:$group"));
    }

    /** @return array{level:int,clean:int} what a stored throttle:<group> setting means */
    public static function readState(?string $stored): array
    {
        $s = $stored !== null ? json_decode($stored, true) : null;
        return is_array($s) ? ['level' => (int) ($s['level'] ?? 0), 'clean' => (int) ($s['clean'] ?? 0)] : ['level' => 0, 'clean' => 0];
    }

    /** @return array<string,int> group => level */
    public function levels(): array
    {
        $out = [];
        foreach (array_keys(self::GROUPS) as $g) $out[$g] = $this->state($g)['level'];
        return $out;
    }

    /** The Postfix text for the current levels. Pure, so tests can read it. */
    public function render(): array
    {
        $master = ["# Generated by Kipsend. Do not edit; it is rewritten every hour.", "# master.cf: one slow transport per provider group."];
        $main = ['# main.cf: how slow each transport is.'];
        $maps = ['# transport_maps: send these domains through their slow transport. Run postmap on this file.'];
        foreach ($this->levels() as $group => $level) {
            if ($level === 0) continue;
            [$conn, $delay] = self::LEVELS[$level];
            $t = 'slow' . $group;
            $master[] = "$t unix - - n - - smtp";
            $main[] = "{$t}_destination_concurrency_limit = $conn";
            $main[] = "{$t}_destination_rate_delay = {$delay}s";
            foreach (self::GROUPS[$group] as $d) $maps[] = "$d $t:";
        }
        if (count($maps) === 1) $maps[] = '# (every provider is at full speed)';
        return [
            'conf' => implode("\n", $master) . "\n\n" . implode("\n", $main) . "\n",
            'transport' => implode("\n", $maps) . "\n",
        ];
    }

    /** Writes both files atomically. Returns true when something changed. */
    private function write(): bool
    {
        if ($this->postfixDir === null || $this->postfixDir === '') return false;
        if (!is_dir($this->postfixDir) && !@mkdir($this->postfixDir, 0755, true) && !is_dir($this->postfixDir)) {
            throw new \RuntimeException('cannot create the Postfix fragment folder');
        }
        $text = $this->render();
        $changed = false;
        foreach (['kipsend-throttle.cf' => $text['conf'], 'kipsend-transport' => $text['transport']] as $name => $body) {
            $path = rtrim($this->postfixDir, '/') . '/' . $name;
            if (is_file($path) && file_get_contents($path) === $body) continue;
            $tmp = $path . '.tmp' . getmypid();
            if (file_put_contents($tmp, $body) === false || !rename($tmp, $path)) {
                @unlink($tmp);
                throw new \RuntimeException("cannot write $name");
            }
            $changed = true;
        }
        if ($changed) ApplyRequest::after($this->postfixDir);
        return $changed;
    }
}
