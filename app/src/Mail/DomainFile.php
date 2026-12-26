<?php // app/src/Mail/DomainFile.php
namespace App\Mail;
use App\Ops\ApplyRequest;

/**
 * Writes a list of domain names for the root helper, one per line. Names that are not plain
 * host names are left out. The output is sorted and carries no timestamp, so an unchanged
 * list leaves the file untouched.
 */
final class DomainFile
{
    /** Same shape the root helper accepts: lowercase host name, at least two labels. */
    private const HOST = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/D';

    public static function path(string $dir, string $file): string { return rtrim($dir, '/') . '/' . $file; }

    /**
     * @param list<mixed> $domains
     * @return array{path:string,count:int,skipped:int,changed:bool}
     */
    public static function write(string $dir, string $file, array $domains): array
    {
        $names = [];
        $skipped = 0;
        foreach ($domains as $domain) {
            $d = strtolower(trim((string) $domain));
            if (strlen($d) > 253 || preg_match(self::HOST, $d) !== 1) { $skipped++; continue; }
            $names[$d] = true;
        }
        $lines = array_keys($names);
        sort($lines, SORT_STRING);
        $text = $lines === [] ? '' : implode("\n", $lines) . "\n";

        $path = self::path($dir, $file);
        $changed = !is_file($path) || file_get_contents($path) !== $text;
        if ($changed) {
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException('Cannot create the Postfix directory.');
            }
            $tmp = $path . '.tmp' . getmypid();
            // The root helper reads this as another user, so it must not stay at a temp file's 0600.
            if (file_put_contents($tmp, $text) === false || !chmod($tmp, 0644) || !rename($tmp, $path)) {
                @unlink($tmp);
                throw new \RuntimeException("Cannot write $path.");
            }
            ApplyRequest::after($dir);
        }
        return ['path' => $path, 'count' => count($lines), 'skipped' => $skipped, 'changed' => $changed];
    }
}
