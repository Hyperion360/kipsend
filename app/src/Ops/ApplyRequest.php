<?php // app/src/Ops/ApplyRequest.php
namespace App\Ops;

/**
 * Asks the root helper to run: a marker beside a file it applies, which kipsend-apply.path
 * watches and the helper removes before it reads anything. The marker therefore stays until a
 * run has started after the last write.
 */
final class ApplyRequest
{
    public const FILE = 'apply-requested';

    /** Call once the new file is in place. If the marker cannot be made, the hourly timer applies it. */
    public static function after(string $dir): void
    {
        @touch(rtrim($dir, '/') . '/' . self::FILE);
    }
}
