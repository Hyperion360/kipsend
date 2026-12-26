<?php // app/src/Ops/WarmUp.php
namespace App\Ops;
use Kip\Database;

/**
 * A global daily send cap that grows on its own while mail stays healthy.
 * A new IP has no reputation, so it earns volume: the cap doubles after each
 * healthy day that actually used most of it, halves after an unhealthy day,
 * and holds when the day was too quiet to prove anything.
 *
 * The cap lives in settings under 'warmup_cap': a number, or 'off' for no cap.
 * With no row at all the starting value applies, so a fresh install is never
 * uncapped by accident.
 */
final class WarmUp
{
    public const DEFAULT_START = 50;
    public const DEFAULT_MAX = 20000;
    public const OFF = 'off';
    /** Settings key: retries of older messages handed over on the day in updated_at. */
    public const RETRIES = 'warmup_retries';
    private const HEALTHY_BOUNCE = 0.02;
    private const HEALTHY_COMPLAINT = 0.0005;
    private const USE_NEEDED = 0.8;

    private Settings $settings;
    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(private Database $db, private int $start = self::DEFAULT_START, private int $max = self::DEFAULT_MAX, ?callable $clock = null, private ?Alerts $alerts = null)
    {
        $this->settings = new Settings($db);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : time(...);
    }

    /** The cap in force today, or null when warm-up is off. Also used by the send path. */
    public static function currentCap(Database $db, int $default = self::DEFAULT_START): ?int
    {
        return self::readCap((new Settings($db))->get('warmup_cap'), $default);
    }

    /** What the stored setting means, for a caller that already has it. */
    public static function readCap(?string $stored, int $default): ?int
    {
        if ($stored === null) return $default;
        return $stored === self::OFF ? null : max(1, (int) $stored);
    }

    /** Messages that count against today's cap. */
    public static function sentToday(Database $db, int $now): int
    {
        // A plain count: it runs on every send, so it must not look at message_events like measure() does.
        $midnight = gmdate('Y-m-d 00:00:00', $now);
        $row = $db->one(
            "SELECT COUNT(*) + COALESCE((SELECT CAST(value AS INTEGER) FROM settings WHERE \"key\" = ? AND updated_at >= ?), 0) AS n
               FROM messages WHERE status NOT IN ('suppressed', 'failed') AND created_at >= ?",
            [self::RETRIES, $midnight, $midnight]
        );
        return (int) $row['n'];
    }

    /** Whether $adding more messages would pass today's cap. Null means warm-up is off. */
    public static function wouldExceed(Database $db, ?int $cap, int $adding, int $now): bool
    {
        return $cap !== null && $adding > 0 && self::sentToday($db, $now) + $adding > $cap;
    }

    /**
     * A retry is one more send today, but the message keeps the day it arrived, so
     * sentToday() would not see it. $by is -1 to give back a slot nothing used.
     */
    public static function countRetry(Database $db, int $now, int $by = 1): void
    {
        $db->query(
            'INSERT INTO settings ("key", value, updated_at) VALUES (?, MAX(0, ?), ?)
             ON CONFLICT("key") DO UPDATE SET
                 value = MAX(0, CASE WHEN settings.updated_at >= ? THEN CAST(settings.value AS INTEGER) + ? ELSE ? END),
                 updated_at = excluded.updated_at',
            [self::RETRIES, $by, gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d 00:00:00', $now), $by, $by]
        );
    }

    public function cap(): ?int { return self::currentCap($this->db, $this->start); }

    public function set(int $cap): void { $this->settings->set('warmup_cap', (string) max(1, $cap), ($this->clock)()); }

    public function off(): void { $this->settings->set('warmup_cap', self::OFF, ($this->clock)()); }

    /** @return array{cap:?int,start:int,max:int,used_today:int,last_day:?string,last_action:?string} */
    public function status(): array
    {
        return [
            'cap' => $this->cap(), 'start' => $this->start, 'max' => $this->max,
            'used_today' => self::sentToday($this->db, ($this->clock)()),
            'last_day' => $this->settings->get('warmup_last_day'),
            'last_action' => $this->settings->get('warmup_last_action'),
        ];
    }

    /**
     * Judges one finished UTC day (yesterday unless told otherwise) and moves
     * the cap. Safe to run twice: a day is judged once.
     *
     * @return array{action:string,cap:?int,day:string,detail:string} action is raised, lowered, held, skipped or off
     */
    public function advance(?string $day = null): array
    {
        $now = ($this->clock)();
        $day ??= gmdate('Y-m-d', $now - 86400);
        $cap = $this->cap();
        if ($cap === null) return ['action' => 'off', 'cap' => null, 'day' => $day, 'detail' => 'Warm-up is switched off.'];
        if ($this->settings->get('warmup_last_day') !== null && $this->settings->get('warmup_last_day') >= $day) {
            return ['action' => 'skipped', 'cap' => $cap, 'day' => $day, 'detail' => "$day was already judged."];
        }

        $m = RateWindow::measure($this->db, null, null, "$day 00:00:00", gmdate('Y-m-d 00:00:00', strtotime("$day 00:00:00 UTC") + 86400));
        $bounce = $m['sends'] > 0 ? $m['bounces'] / $m['sends'] : 0.0;
        $complaint = $m['sends'] > 0 ? $m['complaints'] / $m['sends'] : 0.0;
        $used = $m['sends'] / max(1, $cap);

        $unhealthy = $m['sends'] > 0 && ($bounce >= self::HEALTHY_BOUNCE || $complaint >= self::HEALTHY_COMPLAINT);
        if ($unhealthy) {
            // An operator may set a cap outside start..max; neither rule may move it the wrong way.
            $new = min($cap, max($this->start, intdiv($cap, 2)));
            $action = $new < $cap ? 'lowered' : 'held';
            $seen = sprintf('%s was unhealthy (%d of %d bounced, %d spam reports)', $day, $m['bounces'], $m['sends'], $m['complaints']);
            $detail = $new < $cap
                ? "$seen, so the daily cap goes from $cap to $new."
                : "$seen. The daily cap stays at $cap, which is already at or below the start value of {$this->start}.";
        } elseif ($used >= self::USE_NEEDED) {
            $new = max($cap, min($this->max, $cap * 2));
            $action = $new > $cap ? 'raised' : 'held';
            $detail = $new > $cap
                ? sprintf('%s was healthy and used %d of %d, so the daily cap goes from %d to %d.', $day, $m['sends'], $cap, $cap, $new)
                : "$day was healthy and the cap is already at its maximum ($cap).";
        } else {
            $new = $cap;
            $action = 'held';
            $detail = sprintf('%s used only %d of %d, too little to prove anything, so the daily cap stays at %d.', $day, $m['sends'], $cap, $cap);
        }
        $this->settings->set('warmup_cap', (string) $new, $now);
        $this->settings->set('warmup_last_day', $day, $now);
        $this->settings->set('warmup_last_action', $detail, $now);
        $title = $unhealthy && $action === 'held' ? 'Sending had an unhealthy day' : 'Daily sending cap was lowered';
        $this->alerts?->report('warmup', $unhealthy ? Alerts::WARN : Alerts::OK, $title, $detail);
        return ['action' => $action, 'cap' => $new, 'day' => $day, 'detail' => $detail];
    }
}
