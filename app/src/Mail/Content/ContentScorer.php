<?php // app/src/Mail/Content/ContentScorer.php
namespace App\Mail\Content;

/**
 * Rates the wording of a message before it is sent. Implement this and name the class
 * in KIPSEND_CONTENT_SCORER to plug in your own phrase rules (see docs/content-scoring.md).
 *
 * A scorer is advisory. Returning null means "no opinion": the message is sent unscored.
 * Throwing is tolerated too, the send path logs it and carries on.
 */
interface ContentScorer
{
    public function score(string $subject, ?string $text, ?string $html): ?ContentScore;
}
