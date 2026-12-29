<?php // app/src/Mail/SuppressMap.php
namespace App\Mail;
use App\Ops\ApplyRequest;
use Kip\Database;

/**
 * Writes the suppression list as a Postfix lookup table, so the submission
 * service can refuse a suppressed recipient before it ever queues the mail.
 * This class only writes the text file; turning it into a hash database
 * (postmap) is the cron job's business, and only when an operator configured
 * it. The output is sorted and carries no timestamp, so an unchanged list
 * leaves the file untouched and the postmap step can be skipped.
 */
final class SuppressMap
{
    public const FILE = 'kipsend-suppressed';
    /** settings key set whenever a suppression changes; cron clears it after a sync */
    public const DIRTY_KEY = 'suppress_dirty';
    /** The text Postfix sends back to the client. */
    private const ACTION = 'REJECT 5.7.1 Recipient suppressed by policy';

    public function __construct(private Database $db, private string $dir) {}

    public function path(): string { return rtrim($this->dir, '/') . '/' . self::FILE; }

    /**
     * Streams the rows from the database cursor straight into a temp file, so memory stays flat
     * whatever the list size. email is stored lowercased (every writer in Suppressions does it), so
     * the primary key index already yields them in sorted order with no sort step, and repeats of one
     * address are neighbours and are written once. The result is compared to the current
     * file by hash and only moved into place when it differs.
     *
     * @return array{path:string,count:int,skipped:int,changed:bool}
     */
    public function write(?string $now = null): array
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the Postfix directory.');
        }
        $path = $this->path();
        $body = $path . '.body' . getmypid();
        $tmp = $path . '.tmp' . getmypid();
        // One writer at a time, or an older list read by a slower run could replace a newer one.
        // A file lock, not the database's write lock: reading a long list must not hold up sending.
        // A run as root leaves this file root's. The app can then only read it, which is enough to lock it.
        $name = dirname($path) . '/.' . self::FILE . '.lock';
        $lock = @fopen($name, 'c') ?: @fopen($name, 'r');
        if ($lock === false || !flock($lock, LOCK_EX)) throw new \RuntimeException("Cannot write $path.");
        try {
            $count = 0;
            $skipped = 0;
            $fh = fopen($body, 'wb');
            if ($fh === false) throw new \RuntimeException("Cannot write $path.");
            $stmt = $this->db->query(
                'SELECT email FROM suppressions WHERE expires_at IS NULL OR expires_at > ? ORDER BY email',
                [$now ?? gmdate('Y-m-d H:i:s')]
            );
            $last = null;
            while (($email = $stmt->fetchColumn()) !== false) {
                $e = self::escape((string) $email);
                if ($e === null) { $skipped++; continue; }
                if ($e === $last) continue;
                $last = $e;
                $count++;
                if (fwrite($fh, $e . ' ' . self::ACTION . "\n") === false) throw new \RuntimeException("Cannot write $path.");
            }
            $stmt->closeCursor();
            fclose($fh);

            $header = $this->header($count);
            $ctx = hash_init('sha256');
            hash_update($ctx, $header);
            hash_update_file($ctx, $body);
            $changed = !is_file($path) || !hash_equals(hash_final($ctx), (string) hash_file('sha256', $path));
            if ($changed) {
                $out = fopen($tmp, 'wb');
                $in = fopen($body, 'rb');
                if ($out === false || $in === false || fwrite($out, $header) === false || stream_copy_to_stream($in, $out) === false || !fclose($out)) {
                    throw new \RuntimeException("Cannot write $path.");
                }
                fclose($in);
                // Postfix reads this as another user, so it must not be left at the 0600 a temp file might get.
                if (!chmod($tmp, 0644) || !rename($tmp, $path)) throw new \RuntimeException("Cannot write $path.");
                ApplyRequest::after($this->dir);
            }
        } finally {
            @unlink($body);
            @unlink($tmp);
            fclose($lock);
        }
        return ['path' => $path, 'count' => $count, 'skipped' => $skipped, 'changed' => $changed];
    }

    /**
     * The address as a safe lookup key, or null when no safe form exists. A key
     * ends at whitespace, a leading # starts a comment and a leading space
     * continues the previous line, so anything with those, any control or
     * non-ASCII character, or a quote or backslash is left out rather than
     * written in a form that could mean something else.
     */
    public static function escape(string $email): ?string
    {
        $e = strtolower($email);
        if ($e === '' || strlen($e) > 254) return null;
        if (preg_match('/^[\x21-\x7e]+$/D', $e) !== 1) return null;
        if ($e[0] === '#' || strpbrk($e, "\"\\") !== false) return null;
        if (substr_count($e, '@') !== 1 || $e[0] === '@' || str_ends_with($e, '@')) return null;
        return $e;
    }

    private function header(int $count): string
    {
        return "# Suppressed recipients ($count). Generated by kipsend; do not edit, the next run overwrites it.\n"
            . "# Postfix refuses these at submission. To use it:\n"
            . "#   1. run: postmap hash:" . $this->path() . "  (kipsend does this when postmap_bin is set)\n"
            . "#   2. in main.cf, on the submission service's smtpd_recipient_restrictions, add:\n"
            . "#        check_recipient_access hash:" . $this->path() . "\n"
            . "#   3. run: postfix reload\n";
    }
}
