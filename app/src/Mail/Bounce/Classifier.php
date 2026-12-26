<?php // app/src/Mail/Bounce/Classifier.php
namespace App\Mail\Bounce;

/**
 * Decides what a delivery outcome means for the message and the address.
 * Pure function of the Postfix status, the enhanced status code (DSN) and the
 * reply text.
 *
 * Why these rules: 5.1.0, 5.1.1, 5.1.2, 5.1.6, 5.1.10 and 5.2.1 say the address itself is
 * dead, so one occurrence is enough to stop sending. 5.2.2 (mailbox full),
 * other 5.4.x (routing) and 5.7.x (policy, blocklists) describe the message or
 * our own reputation, so they fail the message but never blame the address. 5.1.3 (bad syntax)
 * is excluded on purpose: it can be our own bug and must not blacklist a
 * real person.
 */
final class Classifier
{
    private const DEAD_ADDRESS = ['5.1.0', '5.1.1', '5.1.2', '5.1.6', '5.1.10', '5.2.1'];
    private const NO_SUCH_DOMAIN = '/host or domain name not found|domain not found|no such domain|nxdomain|name service error.*host not found/i';

    /** True for a well-formed enhanced status code such as 5.1.1. */
    public static function isDsn(string $code): bool
    {
        return preg_match('/^\d\.\d{1,3}\.\d{1,3}$/', $code) === 1;
    }

    public static function classify(string $kind, ?string $dsn, ?string $reply = null): Verdict
    {
        $dsn = $dsn !== null && self::isDsn($dsn) ? $dsn : null;
        $class = $dsn !== null ? $dsn[0] : null;

        return match ($kind) {
            'sent' => new Verdict('none', 'delivered', false, false, true, false),
            'deferred' => new Verdict('soft', 'deferred', false, true, false, self::reputation($dsn)),
            // Postfix gave up retrying. The message failed, and it counts as a soft failure of the address.
            'expired' => new Verdict('soft', 'expired', false, true, false, false),
            'bounced' => $class === '4'
                ? new Verdict('soft', 'bounced', false, true, false, self::reputation($dsn))
                : new Verdict('hard', 'bounced', self::deadAddress($dsn, $reply), false, false, self::reputation($dsn)),
            // Relay mode: the provider took the message. Not a delivery, not a failure.
            'accepted' => new Verdict('none', 'accepted', false, false, false, false),
            default => new Verdict('none', 'failed', false, false, false, false),
        };
    }

    private static function deadAddress(?string $dsn, ?string $reply): bool
    {
        if ($dsn === null) return false;
        if (in_array($dsn, self::DEAD_ADDRESS, true)) return true;
        // Recipient domain does not exist: 5.1.2, or 5.4.4 when the text says the name was not found.
        return $dsn === '5.4.4' && $reply !== null && preg_match(self::NO_SUCH_DOMAIN, $reply) === 1;
    }

    private static function reputation(?string $dsn): bool
    {
        return $dsn !== null && (str_starts_with($dsn, '5.7.') || str_starts_with($dsn, '4.7.'));
    }
}
