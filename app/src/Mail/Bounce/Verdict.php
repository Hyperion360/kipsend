<?php // app/src/Mail/Bounce/Verdict.php
namespace App\Mail\Bounce;

/** What one delivery outcome means. Built only by Classifier. */
final class Verdict
{
    public function __construct(
        /** hard, soft or none (a success) */
        public readonly string $type,
        /** The messages.status this outcome sets. */
        public readonly string $messageStatus,
        /** Suppress the address on this one occurrence. */
        public readonly bool $suppressNow,
        /** Counts toward the consecutive soft failure streak. */
        public readonly bool $countsSoft,
        /** A success: clears the streak and any soft suppression. */
        public readonly bool $resetsStreak,
        /** The reply blames our sending reputation, not the recipient. */
        public readonly bool $reputation,
    ) {}
}
