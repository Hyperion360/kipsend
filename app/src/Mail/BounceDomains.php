<?php // app/src/Mail/BounceDomains.php
namespace App\Mail;
use Kip\Database;

/**
 * Writes the list of bounce domains (one per sending domain) as a plain text
 * file, one name per line. Postfix has to accept mail for each of them before
 * a receiving server can send a bounce report back. The app only writes this
 * file; the root helper (kipsend-apply) checks every line again, turns it into
 * Postfix's routing map and reloads Postfix. The output is sorted and carries
 * no timestamp, so an unchanged list leaves the file untouched.
 */
final class BounceDomains
{
    public const FILE = 'kipsend-bounce-domains';
    /** Same shape the root helper accepts: lowercase host name, at least two labels. */
    private const HOST = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/D';

    public function __construct(private Database $db, private string $dir) {}

    public function path(): string { return rtrim($this->dir, '/') . '/' . self::FILE; }

    /** @return array{path:string,count:int,skipped:int,changed:bool} */
    public function write(): array
    {
        $names = [];
        $skipped = 0;
        foreach ($this->db->all('SELECT bounce_domain FROM domains') as $r) {
            $d = strtolower(trim((string) $r['bounce_domain']));
            if (strlen($d) > 253 || preg_match(self::HOST, $d) !== 1) { $skipped++; continue; }
            $names[$d] = true;
        }
        $lines = array_keys($names);
        sort($lines, SORT_STRING);
        $text = $lines === [] ? '' : implode("\n", $lines) . "\n";

        $path = $this->path();
        $changed = !is_file($path) || file_get_contents($path) !== $text;
        if ($changed) {
            if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
                throw new \RuntimeException('Cannot create the Postfix directory.');
            }
            $tmp = $path . '.tmp' . getmypid();
            // The root helper reads this as another user, so it must not stay at a temp file's 0600.
            if (file_put_contents($tmp, $text) === false || !chmod($tmp, 0644) || !rename($tmp, $path)) {
                @unlink($tmp);
                throw new \RuntimeException("Cannot write $path.");
            }
        }
        return ['path' => $path, 'count' => count($lines), 'skipped' => $skipped, 'changed' => $changed];
    }
}
