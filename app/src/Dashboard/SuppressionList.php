<?php // app/src/Dashboard/SuppressionList.php
namespace App\Dashboard;
use App\Mail\Suppressions;
use Kip\Database;

/** The suppressions screen: search, export and bulk import. */
final class SuppressionList
{
    public const PER_PAGE = 50;
    public const MAX_IMPORT_BYTES = 2_000_000;
    public const MAX_IMPORT_LINES = 20000;
    private const COLUMNS = ['email', 'reason', 'source', 'dsn', 'detail', 'created_at', 'expires_at'];
    /** A cell the export prefixes with a quote, and the import takes one quote off again. */
    private const FORMULA = '[=+\-@\t\r]';

    public function __construct(private Database $db, private Suppressions $suppressions) {}

    /** Whether this can go on the list: the shape of an email address, no longer than one may be. */
    public static function isAddress(string $email): bool
    {
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array{rows: list<array<string,mixed>>, more: bool} */
    public function page(string $q, int $page): array
    {
        $q = strtolower($q);
        $where = $q === '' ? '' : 'WHERE email >= ? AND email < ?'; // prefix search rides the primary key
        $p = $q === '' ? [] : [$q, $q . "\u{10FFFF}"];
        $rows = $this->db->all(
            "SELECT email, reason, source, dsn, detail, created_at, expires_at FROM suppressions $where ORDER BY email LIMIT ? OFFSET ?",
            [...$p, self::PER_PAGE + 1, max(0, $page - 1) * self::PER_PAGE]
        );
        return ['rows' => array_slice($rows, 0, self::PER_PAGE), 'more' => count($rows) > self::PER_PAGE];
    }

    /**
     * The whole list as CSV text, read with one query and one row in memory at a time. The framework's
     * response body is a string, so the finished text is held once (and only once: the rows go through
     * an unlinked temp file, read back in a single allocation of the exact size).
     */
    public function csv(): string
    {
        $out = tmpfile();
        fputcsv($out, self::COLUMNS, ',', '"', '');
        $stmt = $this->db->query('SELECT ' . implode(', ', self::COLUMNS) . ' FROM suppressions ORDER BY email');
        while (($r = $stmt->fetch(\PDO::FETCH_NUM)) !== false) {
            // A cell starting with = + - @ would run as a formula in a spreadsheet; the quote defuses it.
            fputcsv($out, array_map(fn ($v) => $v !== null && preg_match("/^'*" . self::FORMULA . '/', (string) $v) ? "'" . $v : $v, $r), ',', '"', '');
        }
        fflush($out);
        $size = (int) (fstat($out)['size'] ?? 0);
        rewind($out);
        $text = $size > 0 ? (string) fread($out, $size) : '';
        fclose($out);
        return $text;
    }

    /**
     * Validates every line, then writes the good ones in a single transaction.
     * A header row (with an "email" column) maps columns by name; without one, column 1 is the email.
     * An expires_at column keeps a temporary block temporary, and a lapsed one is left out.
     *
     * @return array{accepted:int, rejected:int, lapsed:int, errors:list<string>}
     */
    public function import(string $text): array
    {
        $map = ['email' => 0, 'reason' => 1, 'dsn' => 2, 'detail' => 3];
        $good = [];
        $errors = [];
        $rejected = 0;
        $lapsed = 0;
        $n = 0;
        $now = gmdate('Y-m-d H:i:s');
        if (str_starts_with($text, "\xEF\xBB\xBF")) $text = substr($text, 3); // spreadsheets save "CSV UTF-8" with it
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $i => $line) {
            if (trim($line) === '') continue;
            // +tag@ and -name@ are real addresses, so the export's quote has to come off.
            $cells = array_map(fn ($c) => preg_match("/^'+" . self::FORMULA . '/', (string) $c) ? substr((string) $c, 1) : $c, str_getcsv($line, ',', '"', ''));
            if ($n === 0) { // only the first non-empty line may be a header
                $names = array_map(fn ($c) => strtolower(trim((string) $c)), $cells);
                if (in_array('email', $names, true)) {
                    $map = array_flip($names) + ['email' => 0];
                    $n++;
                    continue;
                }
            }
            $n++;
            if ($n > self::MAX_IMPORT_LINES) { $rejected++; $errors[] = 'Line ' . ($i + 1) . ': over the ' . self::MAX_IMPORT_LINES . ' line limit'; continue; }
            $email = strtolower(trim((string) ($cells[$map['email']] ?? '')));
            $reason = trim((string) ($cells[$map['reason'] ?? 99] ?? '')) ?: 'manual';
            if (!self::isAddress($email)) {
                $rejected++; $errors[] = 'Line ' . ($i + 1) . ': not an email address'; continue;
            }
            if (preg_match('/^[a-z_]{1,32}$/', $reason) !== 1) {
                $rejected++; $errors[] = 'Line ' . ($i + 1) . ': reason must be lowercase letters and underscores'; continue;
            }
            $expires = trim((string) ($cells[$map['expires_at'] ?? 99] ?? ''));
            if ($expires !== '') {
                $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $expires, new \DateTimeZone('UTC'));
                if ($at === false || $at->format('Y-m-d H:i:s') !== $expires) {
                    $rejected++; $errors[] = 'Line ' . ($i + 1) . ': expires_at must be YYYY-MM-DD HH:MM:SS'; continue;
                }
                if ($expires <= $now) { $lapsed++; continue; }
            }
            $good[] = [$email, $reason, trim((string) ($cells[$map['dsn'] ?? 99] ?? '')) ?: null, trim((string) ($cells[$map['detail'] ?? 99] ?? '')) ?: null, $expires ?: null];
        }
        // One transaction: per-row commits would pay one disk sync per address.
        \App\Support\Tx::run($this->db, function () use ($good) {
            foreach ($good as [$email, $reason, $dsn, $detail, $expires]) {
                if ($expires === null) $this->suppressions->addPermanent($email, $reason, 'import', $dsn, $detail, false);
                else $this->suppressions->addTemporary($email, $reason, 'import', $dsn, $detail, expiresAt: $expires, markDirty: false);
            }
            if ($good) $this->suppressions->markDirty();
        });
        return ['accepted' => count($good), 'rejected' => $rejected, 'lapsed' => $lapsed, 'errors' => array_slice($errors, 0, 10)];
    }
}
