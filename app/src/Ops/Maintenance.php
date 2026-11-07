<?php // app/src/Ops/Maintenance.php
namespace App\Ops;
use App\Support\Tx;
use Kip\Database;

/**
 * Weekly upkeep of the main SQLite file: hand freed pages back to the disk and
 * empty the write-ahead log. SQLite never shrinks a file by itself, so after
 * retention deletes old rows the file stays as big as its peak.
 *
 * Shrinking works only when the file was made with auto_vacuum = INCREMENTAL
 * (see docs/deploy.md); otherwise this just empties the log and says so. A full
 * VACUUM is never run from here: it rewrites the whole file under an exclusive
 * lock and needs free disk the size of the database.
 */
final class Maintenance
{
    /** Pages freed per lock hold, about 4 MB, so mail and webhooks can write between chunks. */
    private const CHUNK_PAGES = 1000;
    /** At most this many chunks a run (about 4 GB); the rest waits for next week. */
    private const MAX_CHUNKS = 1000;

    /**
     * @param ?string $path database file; null (an in-memory database) means nothing to do
     * @param int $minBytes databases smaller than this are skipped, since they cost almost nothing
     */
    public function __construct(private Database $db, private ?string $path, private int $minBytes = 67_108_864) {}

    public function run(): string
    {
        if ($this->path === null) return 'skipped, no database file';
        clearstatcache(true, $this->path);
        $size = (int) @filesize($this->path);
        if ($size < $this->minBytes) return 'skipped, database is ' . intdiv($size, 1048576) . ' MB, under ' . intdiv($this->minBytes, 1048576) . ' MB';
        try {
            $pages = 0;
            $incremental = (int) $this->db->one('PRAGMA auto_vacuum')['auto_vacuum'] === 2;
            if ($incremental) {
                for ($i = 0; $i < self::MAX_CHUNKS; $i++) {
                    $free = (int) $this->db->one('PRAGMA freelist_count')['freelist_count'];
                    if ($free === 0) break;
                    // Lock first (Tx::beginWrite) so a busy writer makes us wait our turn instead of failing midway.
                    Tx::beginWrite($this->db);
                    try {
                        $this->db->all('PRAGMA incremental_vacuum(' . self::CHUNK_PAGES . ')');
                        $this->db->commit();
                    } catch (\Throwable $t) {
                        $this->db->rollBack();
                        throw $t;
                    }
                    $pages += min($free, self::CHUNK_PAGES);
                }
            }
            // TRUNCATE waits for readers to finish and cannot run inside a transaction.
            $wal = $this->db->one('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (\PDOException $e) {
            if (stripos($e->getMessage(), 'locked') !== false || stripos($e->getMessage(), 'busy') !== false) return 'skipped, database busy, will try again next week';
            throw $e;
        }
        clearstatcache(true, $this->path);
        $now = (int) @filesize($this->path);
        $note = $incremental ? "$pages pages returned" : 'auto_vacuum is off, so the file cannot shrink (docs/deploy.md explains how to turn it on)';
        return $note . ', log ' . ((int) ($wal['busy'] ?? 0) === 1 ? 'not fully emptied (readers busy)' : 'emptied') . ', file ' . intdiv($size, 1048576) . ' MB to ' . intdiv($now, 1048576) . ' MB';
    }
}
