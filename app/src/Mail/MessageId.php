<?php // app/src/Mail/MessageId.php
namespace App\Mail;

/**
 * A message's public id: "msg_" and 24 hex characters. It travels in the bounce
 * address and in unsubscribe links. deploy/postfix/bounce_recipients spells the
 * same shape for Postfix, so the two change together.
 */
final class MessageId
{
    /** A regex fragment: each caller adds its own delimiters, anchors and flags. */
    public const PATTERN = 'msg_[0-9a-f]{24}';

    /** @param string $raw the id's 12 bytes */
    public static function fromBytes(string $raw): string
    {
        return 'msg_' . bin2hex($raw);
    }

    /** The envelope sender of a message, so a bounce comes back naming it. */
    public static function bounceAddress(string $publicId, string $bounceDomain): string
    {
        return 'bounce+' . $publicId . '@' . $bounceDomain;
    }
}
