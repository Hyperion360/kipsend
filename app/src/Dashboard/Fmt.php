<?php // app/src/Dashboard/Fmt.php
namespace App\Dashboard;

/** Small number and label formatters shared by the dashboard views. */
final class Fmt
{
    public static function num(int|float|string|null $n): string
    {
        return number_format((float) $n);
    }

    /** A ratio as a percent, or an em-free dash when there is nothing to divide by. */
    public static function pct(int $part, int $whole): string
    {
        return $whole <= 0 ? 'n/a' : rtrim(rtrim(number_format($part * 100 / $whole, 2), '0'), '.') . '%';
    }

    /** "hard_bounce" becomes "Hard bounce". */
    public static function label(?string $s): string
    {
        return $s === null || $s === '' ? '' : ucfirst(str_replace('_', ' ', $s));
    }

    /** Badge tone for a message status. The tone is a hint; the badge always carries the word too. */
    public static function tone(string $status): string
    {
        return match ($status) {
            'delivered', 'sent', 'active' => 'ok',
            'queued', 'deferred', 'pending' => 'warn',
            'bounced', 'failed', 'expired', 'suppressed', 'complaint', 'disabled' => 'bad',
            default => 'mute',
        };
    }
}
