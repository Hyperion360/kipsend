<?php // app/src/Mail/Content/ScorerFactory.php
namespace App\Mail\Content;

/** Builds the scorer named in config. Unset means disabled; a bad name fails loudly at boot. */
final class ScorerFactory
{
    /** @param array<string,mixed> $kipsend the 'kipsend' config section, handed to the scorer's constructor */
    public static function make(?string $class, array $kipsend = []): ContentScorer
    {
        $class = $class === null ? '' : ltrim(trim($class), '\\');
        if ($class === '') return new NullScorer();
        if (!class_exists($class)) {
            throw new \RuntimeException("KIPSEND_CONTENT_SCORER names a class that does not exist: $class");
        }
        if (!is_subclass_of($class, ContentScorer::class)) {
            throw new \RuntimeException("KIPSEND_CONTENT_SCORER must name a class implementing " . ContentScorer::class . ": $class");
        }
        return new $class($kipsend);
    }
}
