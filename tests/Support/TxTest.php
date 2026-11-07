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
