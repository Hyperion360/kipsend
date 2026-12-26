<?php // app/src/Dashboard/Fmt.php
namespace App\Dashboard;

/** Small number and label formatters shared by the dashboard views. */
final class Fmt
{
    /** DNS checks whose name is an abbreviation, which label() would otherwise spell like a word. */
    private const CHECKS = ['ptr' => 'PTR', 'dkim' => 'DKIM', 'spf' => 'SPF', 'dmarc' => 'DMARC', 'bounce_mx' => 'Bounce MX',
        'spf_bounce' => 'Bounce SPF', 'port25' => 'Port 25', 'mta_sts' => 'MTA-STS', 'forward_dns' => 'Forward DNS'];

    public static function num(int|float|string|null $n): string
    {
        return number_format((float) $n);
    }

    /** A ratio as a percent, or an em-free dash when there is nothing to divide by. */
    public static function pct(int $part, int $whole): string
    {
        return $whole <= 0 ? 'n/a' : rtrim(rtrim(number_format($part * 100 / $whole, 2), '0'), '.') . '%';
    }

    /** The badge on a key that is close to its daily limit, or has used all of it. */
    public static function limitLabel(int $used, int $limit): string
    {
        return $used >= $limit ? 'At limit' : 'Near limit';
    }

    /** "hard_bounce" becomes "Hard bounce". */
    public static function label(?string $s): string
    {
        return self::CHECKS[$s ?? ''] ?? ucfirst(str_replace('_', ' ', $s ?? ''));
    }

    /** A domain's state, in the words its buttons use: a disabled one is "Off". */
    public static function domainState(string $status): string
    {
        return $status === 'disabled' ? 'Off' : self::label($status);
    }

    /** Badge tone for a message status. The tone is a hint; the badge always carries the word too. */
    public static function tone(string $status): string
    {
        return match ($status) {
            'delivered', 'sent', 'active' => 'ok',
            'queued', 'accepted', 'deferred', 'pending' => 'warn',
            'bounced', 'failed', 'expired', 'suppressed', 'complaint', 'disabled' => 'bad',
            default => 'mute',
        };
    }

    /** Badge tone for a webhook delivery: arrived, given up on, or still being tried. */
    public static function deliveryTone(string $state): string
    {
        return match ($state) { 'delivered' => 'ok', 'dead' => 'bad', default => 'warn' };
    }

    /** Badge tone for a content rating; the badge always carries the rating word and the number. */
    public static function ratingTone(?string $rating): string
    {
        return match ($rating) { 'Great' => 'ok', 'Okay' => 'warn', 'Poor' => 'bad', default => 'mute' };
    }

    /** "Great (92)", or "Not scored" when no scorer was active. */
    public static function scoreText(mixed $score, ?string $rating): string
    {
        return $score === null || $rating === null ? 'Not scored' : $rating . ' (' . (int) $score . ')';
    }

    /**
     * One word and a tone for a DNS check status. A missing status means it was never checked.
     *
     * @return array{0:string,1:string} label, tone
     */
    public static function check(?string $status): array
    {
        return match ($status) {
            'pass' => ['OK', 'ok'],
            'warn' => ['Warning', 'warn'],
            'fail' => ['Failing', 'bad'],
            'unknown' => ['Unknown', 'mute'],
            default => ['Not checked', 'mute'],
        };
    }
}
