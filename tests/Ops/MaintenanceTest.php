<?php // tests/Ops/MaintenanceTest.php
namespace App\Tests\Ops;
use App\Ops\Maintenance;
use Kip\Database;
use PHPUnit\Framework\TestCase;

final class MaintenanceTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/kipsend-maint-' . bin2hex(random_bytes(4)) . '.sqlite';
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $x) @unlink($this->file . $x);
    }

    /** A database with incremental auto-vacuum on, about 3 MB of rows, then most of them deleted. */
    private function bloated(bool $incremental = true): Database
    {
        $raw = new \PDO('sqlite:' . $this->file);
        if ($incremental) $raw->exec('PRAGMA auto_vacuum = INCREMENTAL');
        $raw->exec('CREATE TABLE settings ("key" TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
        $raw->exec('CREATE TABLE blob_rows (id INTEGER PRIMARY KEY, v BLOB)');
        $raw = null;
        $db = new Database('sqlite:' . $this->file);
        $db->begin();
        for ($i = 0; $i < 300; $i++) $db->query('INSERT INTO blob_rows (v) VALUES (?)', [str_repeat('x', 10000)]);
        $db->commit();
        $db->query('DELETE FROM blob_rows');
        return $db;
    }

    public function test_it_gives_freed_pages_back_and_empties_the_wal(): void
    {
        $db = $this->bloated();
        $db->all('PRAGMA wal_checkpoint(TRUNCATE)');
        clearstatcache();
        $before = filesize($this->file);
        $this->assertGreaterThan(0, (int) $db->one('PRAGMA freelist_count')['freelist_count']);

        $note = (new Maintenance($db, $this->file, 1000))->run();

        clearstatcache();
        $this->assertLessThan($before, filesize($this->file));
        $this->assertSame(0, (int) $db->one('PRAGMA freelist_count')['freelist_count']);
        $this->assertSame(0, (int) @filesize($this->file . '-wal'), 'the log file is truncated');
        $this->assertStringContainsString('pages returned', $note);
    }

    public function test_a_small_database_is_left_alone(): void
    {
        $db = $this->bloated();
        $free = (int) $db->one('PRAGMA freelist_count')['freelist_count'];
        $note = (new Maintenance($db, $this->file, 50_000_000))->run();
        $this->assertStringContainsString('skipped', $note);
        $this->assertSame($free, (int) $db->one('PRAGMA freelist_count')['freelist_count']);
    }

    public function test_without_incremental_auto_vacuum_it_only_checkpoints_and_says_how_to_enable_shrinking(): void
    {
        $db = $this->bloated(false);
        $note = (new Maintenance($db, $this->file, 1000))->run();
        $this->assertStringContainsString('auto_vacuum is off', $note);
        $this->assertGreaterThan(0, (int) $db->one('PRAGMA freelist_count')['freelist_count']);
        $this->assertSame(0, (int) @filesize($this->file . '-wal'));
    }

    public function test_it_waits_for_the_write_lock_through_the_busy_timeout_and_skips_when_it_stays_taken(): void
    {
        $db = $this->bloated();
        $holder = new Database('sqlite:' . $this->file);
        $db->exec('PRAGMA busy_timeout = 50');
        \App\Support\Tx::beginWrite($holder);
        try {
            $note = (new Maintenance($db, $this->file, 1000))->run();
        } finally {
            $holder->rollBack();
        }
        $this->assertStringContainsString('database busy', $note);
        $this->assertGreaterThan(0, (int) $db->one('PRAGMA freelist_count')['freelist_count'], 'nothing half done');
    }

    public function test_a_memory_database_is_skipped(): void
    {
        $app = new \Kip\App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app']);
        $this->assertStringContainsString('skipped', (new Maintenance($app->container->make(Database::class), null, 0))->run());
    }
}
