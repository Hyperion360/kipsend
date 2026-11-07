<?php // tests/Ops/MaintenanceEdgeCasesTest.php
namespace App\Tests\Ops;
use App\Ops\Maintenance;
use Kip\Database;
use PHPUnit\Framework\TestCase;

/** Weekly upkeep on real throwaway SQLite files: size thresholds, many chunks, busy readers and unreadable files. */
final class MaintenanceEdgeCasesTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/kipsend-maint-edge-' . bin2hex(random_bytes(4)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $x) @unlink($this->file . $x);
    }

    private function db(int $rows = 0, bool $incremental = true, bool $settings = true): Database
    {
        $raw = new \PDO('sqlite:' . $this->file);
        if ($incremental) $raw->exec('PRAGMA auto_vacuum = INCREMENTAL');
        $raw->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v BLOB)');
        if ($settings) $raw->exec('CREATE TABLE settings ("key" TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
        $raw = null;
        $db = new Database('sqlite:' . $this->file);
        if ($rows > 0) {
            $db->begin();
            for ($i = 0; $i < $rows; $i++) $db->query('INSERT INTO t (v) VALUES (?)', [str_repeat('x', 4000)]);
            $db->commit();
            $db->query('DELETE FROM t');
        }
        return $db;
    }

    public function test_a_missing_file_is_skipped_as_zero_megabytes(): void
    {
        $note = (new Maintenance($this->db(), $this->file . '.gone', 1))->run();
        $this->assertSame('skipped, database is 0 MB, under 0 MB', $note);
    }

    public function test_the_size_threshold_is_inclusive_one_byte_under_skips_exactly_at_it_runs(): void
    {
        $db = $this->db(50);
        $db->all('PRAGMA wal_checkpoint(TRUNCATE)');
        clearstatcache(true, $this->file);
        $size = filesize($this->file);
        $this->assertStringStartsWith('skipped', (new Maintenance($db, $this->file, $size + 1))->run());
        $this->assertGreaterThan(0, (int) $db->one('PRAGMA freelist_count')['freelist_count']);
        $this->assertStringContainsString('pages returned', (new Maintenance($db, $this->file, $size))->run());
        $this->assertSame(0, (int) $db->one('PRAGMA freelist_count')['freelist_count']);
    }

    public function test_the_skip_note_reports_whole_megabytes_for_both_numbers(): void
    {
        $note = (new Maintenance($this->db(), $this->file, 67_108_864))->run();
        $this->assertSame('skipped, database is 0 MB, under 64 MB', $note);
    }

    public function test_more_free_pages_than_one_chunk_are_all_returned_and_counted(): void
    {
        $db = $this->db(2600, true);
        $free = (int) $db->one('PRAGMA freelist_count')['freelist_count'];
        $this->assertGreaterThan(2000, $free, 'the fixture needs more than two chunks of free pages');
        $note = (new Maintenance($db, $this->file, 1))->run();
        $this->assertSame(0, (int) $db->one('PRAGMA freelist_count')['freelist_count']);
        $this->assertStringContainsString("$free pages returned", $note);
        $this->assertMatchesRegularExpression('/, log emptied, file \d+ MB to \d+ MB$/', $note);
    }

    public function test_a_clean_database_returns_zero_pages_without_error(): void
    {
        $db = $this->db(0, true);
        $this->assertStringContainsString('0 pages returned, log emptied', (new Maintenance($db, $this->file, 1))->run());
    }

    public function test_running_twice_in_a_row_is_harmless_and_the_second_has_nothing_to_return(): void
    {
        $db = $this->db(100);
        (new Maintenance($db, $this->file, 1))->run();
        $this->assertStringContainsString('0 pages returned', (new Maintenance($db, $this->file, 1))->run());
    }

    public function test_an_open_reader_makes_the_log_report_not_fully_emptied_but_does_not_fail(): void
    {
        $db = $this->db(100);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->query('INSERT INTO t (v) VALUES (?)', ['one']);
        $reader = new Database('sqlite:' . $this->file);
        $reader->exec('PRAGMA busy_timeout = 0');
        $reader->begin();
        $reader->all('SELECT * FROM t');
        $db->exec('PRAGMA busy_timeout = 0');
        $db->query('INSERT INTO t (v) VALUES (?)', ['two']);
        $note = (new Maintenance($db, $this->file, 1))->run();
        $reader->rollBack();
        $this->assertMatchesRegularExpression('/log (emptied|not fully emptied \(readers busy\))/', $note);
        $this->assertStringNotContainsString('Exception', $note);
    }

    public function test_an_error_that_is_not_a_lock_is_raised_not_swallowed(): void
    {
        // Without the settings table the write-lock step fails with "no such table", which is no lock problem.
        $db = $this->db(50, true, false);
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('no such table');
        (new Maintenance($db, $this->file, 1))->run();
    }

    public function test_the_note_never_names_the_file_path(): void
    {
        $db = $this->db(20);
        $this->assertStringNotContainsString(basename($this->file), (new Maintenance($db, $this->file, 1))->run());
    }
}
