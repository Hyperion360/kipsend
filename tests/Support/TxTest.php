<?php // tests/Support/TxTest.php
namespace App\Tests\Support;
use App\Support\Tx;
use Kip\Database;
use PHPUnit\Framework\TestCase;

final class TxTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/kipsend-tx-' . bin2hex(random_bytes(4)) . '.sqlite';
        $a = new Database('sqlite:' . $this->file);
        $a->query('CREATE TABLE settings (k TEXT PRIMARY KEY, v TEXT)');
        $a->query('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $x) @unlink($this->file . $x);
    }

    public function test_a_plain_begin_fails_at_once_when_another_writer_slips_in_after_our_read(): void
    {
        [$a, $b] = [new Database('sqlite:' . $this->file), new Database('sqlite:' . $this->file)];
        $a->begin();
        $a->all('SELECT * FROM t');
        $b->query("INSERT INTO t (v) VALUES ('b')");
        $this->expectException(\PDOException::class);
        try { $a->query("INSERT INTO t (v) VALUES ('a')"); } finally { $a->rollBack(); }
    }

    public function test_beginWrite_holds_the_write_lock_so_others_wait_and_our_commit_succeeds(): void
    {
        [$a, $b] = [new Database('sqlite:' . $this->file), new Database('sqlite:' . $this->file)];
        $b->exec('PRAGMA busy_timeout = 50');
        Tx::beginWrite($a);
        $a->all('SELECT * FROM t');
        try {
            $b->query("INSERT INTO t (v) VALUES ('b')");
            $this->fail('the second writer should have had to wait');
        } catch (\PDOException) {
            // It waited out its (short) timeout, which is the point: it did not slip in between our read and write.
        }
        $a->query("INSERT INTO t (v) VALUES ('a')");
        $a->commit();
        $this->assertSame(['a'], array_column($b->all('SELECT v FROM t'), 'v'));
    }

    public function test_nested_use_does_not_lock_again_and_leaves_the_outer_transaction_alone(): void
    {
        $a = new Database('sqlite:' . $this->file);
        $a->begin();
        Tx::beginWrite($a);
        $this->assertSame(2, $a->transactionDepth());
        $a->commit();
        $a->commit();
        $this->assertSame(0, $a->transactionDepth());
    }

    public function test_a_lock_that_never_frees_leaves_no_transaction_open(): void
    {
        [$a, $b] = [new Database('sqlite:' . $this->file), new Database('sqlite:' . $this->file)];
        $a->exec('PRAGMA busy_timeout = 50');
        $b->exec('BEGIN IMMEDIATE');
        try {
            Tx::run($a, fn () => null);
            $this->fail('the lock is held, so taking it should fail');
        } catch (\PDOException) {
        }
        $this->assertSame(0, $a->transactionDepth());
        $b->exec('ROLLBACK');
        Tx::run($a, fn () => $a->query("INSERT INTO t (v) VALUES ('after')"));
        $this->assertSame(['after'], array_column($b->all('SELECT v FROM t'), 'v'), 'the next write is really committed');
    }

    public function test_run_commits_and_returns_the_closure_result(): void
    {
        [$a, $b] = [new Database('sqlite:' . $this->file), new Database('sqlite:' . $this->file)];
        $result = Tx::run($a, function () use ($a) {
            $a->query("INSERT INTO t (v) VALUES ('x')");
            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertSame(0, $a->transactionDepth());
        $this->assertSame(['x'], array_column($b->all('SELECT v FROM t'), 'v'));
    }

    public function test_run_rolls_back_and_rethrows_when_the_closure_throws(): void
    {
        [$a, $b] = [new Database('sqlite:' . $this->file), new Database('sqlite:' . $this->file)];
        try {
            Tx::run($a, function () use ($a) {
                $a->query("INSERT INTO t (v) VALUES ('x')");
                throw new \RuntimeException('boom');
            });
            $this->fail('the exception should have been rethrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame(0, $a->transactionDepth());
        $this->assertSame([], $b->all('SELECT v FROM t'));
    }

    public function test_run_nested_in_an_outer_transaction_leaves_the_outer_one_open(): void
    {
        $a = new Database('sqlite:' . $this->file);
        $a->begin();
        $depth = Tx::run($a, fn () => $a->transactionDepth());
        $this->assertSame(2, $depth);
        $this->assertSame(1, $a->transactionDepth());
        $a->commit();
        $this->assertSame(0, $a->transactionDepth());
    }

    public function test_no_application_class_opens_a_plain_transaction(): void
    {
        $plain = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/app/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php' || $f->getFilename() === 'Tx.php') continue;
            if (preg_match('/->db->begin\(\)|\$db->begin\(\)/', (string) file_get_contents($f->getPathname())) === 1) $plain[] = $f->getFilename();
        }
        $this->assertSame([], $plain, 'use Tx::beginWrite: a plain begin fails at once if another writer commits after our first read');
    }
}
