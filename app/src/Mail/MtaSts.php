<?php // app/src/Mail/MtaSts.php
namespace App\Mail;

use App\Provider\ProviderConfig;

/**
 * The MTA-STS policy (RFC 8461) as far as DNS needs it: whether this install
 * publishes one, its mode and lifetime, and the id that tells senders it
 * changed. A null mode means the feature is switched off. Pure.
 */
final class MtaSts
{
    /** Relayed mail has its bounces go to the provider, so there is no MX of ours to protect. */
    public static function enabled(?string $mode, ProviderConfig $provider): bool
    {
        return $mode !== null && !$provider->isRelay();
    }

    /** testing, enforce or none; anything else is testing, the mode that cannot lose mail. */
    public static function mode(string $value): string
    {
        $value = strtolower(trim($value));
        return in_array($value, ['testing', 'enforce', 'none'], true) ? $value : 'testing';
    }

    /** Seconds a sender may cache the policy: a week once enforced, a day while it may still change. */
    public static function maxAge(string $mode): int
    {
        return self::mode($mode) === 'enforce' ? 604800 : 86400;
    }

    public static function id(string $mode, string $mx): string
    {
        $mode = self::mode($mode);
        return substr(hash('sha256', $mode . "\n" . $mx . "\n" . self::maxAge($mode)), 0, 16);
    }

    /** The value of the _mta-sts TXT record. */
    public static function txtValue(string $mode, string $mx): string
    {
        return 'v=STSv1; id=' . self::id($mode, $mx);
    }
}
