<?php // app/src/Support/Text.php
namespace App\Support;

/** Text from outside (a server's reply, an exception's message) on its way to a row or a notice. */
final class Text
{
    /** Valid UTF-8 of at most $bytes bytes, never cut inside a character. */
    public static function clip(string $text, int $bytes): string
    {
        return mb_strcut(mb_scrub($text, 'UTF-8'), 0, $bytes, 'UTF-8');
    }
}
