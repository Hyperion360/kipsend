<?php // app/src/Support/Tx.php
namespace App\Support;
use Kip\Database;

/**
 * Starts a transaction that will read first and write later.
 *
 * SQLite begins a plain transaction without any lock. If another process commits a write
 * after our first read, our first write then fails at once with "database is locked", and
 * the busy timeout is never tried. Taking the write lock up front (a delete that matches
 * nothing) makes us wait our turn instead. Only the outermost begin takes it.
 */
final class Tx
{
    public static function beginWrite(Database $db): void
    {
        $db->begin();
        if ($db->transactionDepth() !== 1) return;
        try {
            $db->query('DELETE FROM settings WHERE 0');
        } catch (\Throwable $e) {
            // Waited out the busy timeout. Left open, this transaction would swallow every later commit.
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Runs $fn inside beginWrite and commits. Returns what $fn returns. If $fn throws, the
     * transaction is rolled back and the exception is rethrown.
     */
    public static function run(Database $db, callable $fn): mixed
    {
        self::beginWrite($db);
        try {
            $result = $fn();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}
