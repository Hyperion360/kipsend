<?php // app/src/Mail/Content/NullScorer.php
namespace App\Mail\Content;

/** The default: scoring is switched off, every message goes out unscored. */
final class NullScorer implements ContentScorer
{
    public function score(string $subject, ?string $text, ?string $html): ?ContentScore
    {
        return null;
    }
}
