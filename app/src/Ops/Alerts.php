<?php // app/src/Ops/Alerts.php
namespace App\Ops;
use Kip\Database;

/**
 * State-change alerting. Every watched thing reports its current state (ok,
 * warn or fail) under a stable key. We tell the operator when the state
 * changes, once a day while it stays bad, and once more when it recovers.
 * Repeated runs that see the same state say nothing.
 */
final class Alerts
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';
    private const REMINDER_SECONDS = 86400;

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(private Database $db, private Notifier $notifier, ?callable $clock = null)
    {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : time(...);
    }

    /**
     * @param string $title short name of the thing, used in the subject
     * @param bool $force notify even if the state did not change (a further step in a worsening situation)
     * @return bool true when a notification went out on at least one channel
     */
    public function report(string $key, string $state, string $title, string $detail = '', bool $force = false): bool
    {
        $now = ($this->clock)();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $row = $this->db->one('SELECT * FROM alerts WHERE "key" = ?', [$key]);

        if ($row === null) {
            $this->db->query('INSERT INTO alerts ("key", state, since, last_notified_at, detail) VALUES (?,?,?,NULL,?)', [$key, $state, $stamp, $detail]);
            // A first sighting that is fine needs no message.
            return $state !== self::OK && $this->notify($key, $state, $title, $detail, false);
        }

        $changed = $row['state'] !== $state;
        if ($changed && $state === self::OK && $row['last_notified_at'] !== null) {
            // A recovery the operator was never told about is not recorded as done: the stored state
            // stays bad until the note goes out, so the next run tries again.
            $this->db->query('UPDATE alerts SET detail = ? WHERE "key" = ?', [$detail, $key]);
            $sent = $this->notify($key, $state, $title, $detail, false);
            if ($sent) $this->db->query('UPDATE alerts SET state = ?, since = ? WHERE "key" = ?', [$state, $stamp, $key]);
            return $sent;
        }
        if ($changed) {
            $this->db->query('UPDATE alerts SET state = ?, since = ?, detail = ? WHERE "key" = ?', [$state, $stamp, $detail, $key]);
        } else {
            $this->db->query('UPDATE alerts SET detail = ? WHERE "key" = ?', [$detail, $key]);
        }

        if ($state === self::OK) {
            // Only a recovery is worth a note; an ok that stays ok is silence.
            return $changed && $row['last_notified_at'] !== null && $this->notify($key, $state, $title, $detail, false);
        }
        $last = $row['last_notified_at'] !== null ? strtotime($row['last_notified_at'] . ' UTC') : null;
        $due = $changed || $force || $last === null || $now - $last >= self::REMINDER_SECONDS;
        return $due && $this->notify($key, $state, $title, $detail, !$changed && !$force && $last !== null);
    }

    /** @return list<array{key:string,state:string,since:string,detail:string}> everything not ok, worst first */
    public function open(): array
    {
        return $this->db->all("SELECT \"key\", state, since, detail FROM alerts WHERE state != 'ok' ORDER BY CASE state WHEN 'fail' THEN 0 ELSE 1 END, since");
    }

    private function notify(string $key, string $state, string $title, string $detail, bool $reminder): bool
    {
        $subject = match ($state) {
            self::OK => "Recovered: $title",
            self::FAIL => "Problem: $title",
            default => "Warning: $title",
        };
        $body = match ($state) {
            self::OK => "$title is back to normal." . ($detail !== '' ? "\n\n$detail" : ''),
            default => $detail !== '' ? $detail : $title,
        };
        if ($reminder) $body .= "\n\n(Reminder: this is still not fixed.)";
        $result = $this->notifier->send($subject, $body);
        $sent = Notifier::delivered($result);
        // If nothing got through, leave last_notified_at alone so the next run tries again.
        if ($sent) $this->db->query('UPDATE alerts SET last_notified_at = ? WHERE "key" = ?', [gmdate('Y-m-d H:i:s', ($this->clock)()), $key]);
        return $sent;
    }
}
