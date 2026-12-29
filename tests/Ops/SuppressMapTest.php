<?php // tests/Ops/SuppressMapTest.php
namespace App\Tests\Ops;
use App\Mail\{SuppressMap, Suppressions};
use App\Ops\{Retention, Services, Settings};

final class SuppressMapTest extends OpsTestCase
{
    private string $dir;
    /** @var list<list<string>> */
    private array $ran = [];
    private int $postmapCode = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->spool . '/postfix';
    }

    private function map(): SuppressMap { return new SuppressMap($this->db, $this->dir); }

    private function services(string $postmap = ''): Services
    {
        return new Services($this->db, ['kipsend' => [
            'server_ip' => '', 'helo_name' => '', 'dkim_dir' => $this->spool . '/dkim', 'postfix_dir' => $this->dir, 'postmap_bin' => $postmap,
            'sendmail' => dirname(__DIR__, 2) . '/bin/fake-sendmail', 'breaker' => [], 'warmup_start' => 50,
        ]], ['clock' => fn() => $this->now, 'shell' => function (array $argv): array { $this->ran[] = $argv; return ['code' => $this->postmapCode, 'out' => 'boom']; }]);
    }

    private function add(string $email, ?string $expires = null): void
    {
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at, expires_at) VALUES (?, 'hard_bounce', 't', ?, ?)", [strtolower($email), $this->stamp(), $expires]); // stored lowercased, as Suppressions does
    }

    public function test_only_one_writer_works_on_the_list_at_a_time(): void
    {
        // Two runs at once could put the older list over the newer one.
        $this->add('a@dest.test');
        mkdir($this->dir);
        $lock = fopen($this->dir . '/.' . SuppressMap::FILE . '.lock', 'c');
        $free = null;
        $this->db->onQuery(function (string $sql) use ($lock, &$free): void {
            if (!str_contains($sql, 'FROM suppressions')) return;
            $free = flock($lock, LOCK_EX | LOCK_NB);
            if ($free) flock($lock, LOCK_UN);
        });
        $this->map()->write($this->stamp());
        $this->db->onQuery(static fn () => null);
        $this->assertFalse($free, 'another run could read the list meanwhile');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB), 'the lock is let go once the file is written');
    }

    public function test_a_lock_file_left_by_a_run_as_root_does_not_stop_later_runs(): void
    {
        // Root's run makes the file root-owned and 0644: the app user can read it but not write it.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) $this->markTestSkipped('root can write any file');
        $this->add('a@dest.test');
        mkdir($this->dir);
        $path = $this->dir . '/.' . SuppressMap::FILE . '.lock';
        touch($path);
        chmod($path, 0444);
        $probe = fopen($path, 'r');
        $free = null;
        $this->db->onQuery(function (string $sql) use ($probe, &$free): void {
            if (!str_contains($sql, 'FROM suppressions')) return;
            $free = flock($probe, LOCK_EX | LOCK_NB);
            if ($free) flock($probe, LOCK_UN);
        });
        $count = $this->map()->write($this->stamp())['count'];
        $this->db->onQuery(static fn () => null);
        $this->assertSame(1, $count);
        $this->assertFalse($free, 'it still takes the lock');
    }

    public function test_it_writes_one_reject_line_per_active_address_sorted(): void
    {
        $this->add('zed@dest.test');
        $this->add('Ann@Dest.test');
        $this->add('old@dest.test', $this->stamp(-60));
        $this->add('later@dest.test', $this->stamp(3600));
        $w = $this->map()->write($this->stamp());
        $this->assertSame(['count' => 3, 'skipped' => 0, 'changed' => true], ['count' => $w['count'], 'skipped' => $w['skipped'], 'changed' => $w['changed']]);
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($w['path'])), fn ($l) => $l !== '' && $l[0] !== '#'));
        $this->assertSame([
            'ann@dest.test REJECT 5.7.1 Recipient suppressed by policy',
            'later@dest.test REJECT 5.7.1 Recipient suppressed by policy',
            'zed@dest.test REJECT 5.7.1 Recipient suppressed by policy',
        ], $lines);
        $this->assertSame('0644', substr(sprintf('%o', fileperms($w['path'])), -4));
        $this->assertSame([], glob($this->dir . '/*.tmp*'), 'no temp file left behind');
    }

    public function test_an_unchanged_list_does_not_touch_the_file(): void
    {
        $this->add('a@dest.test');
        $first = $this->map()->write($this->stamp());
        $past = time() - 5000;
        touch($first['path'], $past);
        clearstatcache();
        $second = $this->map()->write($this->stamp());
        $this->assertFalse($second['changed']);
        clearstatcache();
        $this->assertSame($past, filemtime($first['path']), 'not rewritten');
        $this->add('b@dest.test');
        $this->assertTrue($this->map()->write($this->stamp())['changed']);
    }

    public function test_output_is_deterministic_whatever_the_insert_order(): void
    {
        foreach (['c@x.test', 'a@x.test', 'b@x.test'] as $e) $this->add($e);
        $a = $this->map()->write($this->stamp());
        $one = file_get_contents($a['path']);
        $this->db->query('DELETE FROM suppressions');
        foreach (['b@x.test', 'c@x.test', 'a@x.test'] as $e) $this->add($e);
        $this->map()->write($this->stamp());
        $this->assertSame($one, file_get_contents($a['path']));
    }

    public function test_addresses_that_could_change_the_meaning_of_a_line_are_left_out(): void
    {
        $bad = ["a b@x.test", "#hash@x.test", "q\"uote@x.test", "back\\slash@x.test", "two@@x.test", "nonascii\u{e9}@x.test", "tab\t@x.test", "nl\n@x.test", '@x.test', 'user@', 'noat'];
        foreach ($bad as $e) $this->add($e);
        $this->add('fine+tag@x.test');
        $w = $this->map()->write($this->stamp());
        $this->assertSame(1, $w['count']);
        $this->assertSame(count($bad), $w['skipped']);
        $body = (string) file_get_contents($w['path']);
        $this->assertStringContainsString("fine+tag@x.test REJECT", $body);
        $this->assertSame(1, substr_count($body, "\n" . 'fine+tag@x.test'), 'exactly one data line');
        foreach (['a b', "\t", 'nonascii', 'noat'] as $s) $this->assertStringNotContainsString($s, $body);
    }

    public function test_sync_without_postmap_bin_writes_the_file_and_skips_postmap_with_a_message(): void
    {
        $this->add('a@dest.test');
        $msg = $this->services()->suppressSync();
        $this->assertStringContainsString('postmap skipped (postmap_bin not set)', $msg);
        $this->assertSame([], $this->ran, 'the app never runs postmap on its own');
        $this->assertFileExists($this->dir . '/kipsend-suppressed');
    }

    public function test_sync_runs_postmap_only_when_something_changed_or_is_dirty(): void
    {
        $this->add('a@dest.test');
        $svc = $this->services('/usr/sbin/postmap');
        $this->assertStringContainsString('postmap ran', $svc->suppressSync());
        $this->assertSame([['/usr/sbin/postmap', 'hash:' . $this->dir . '/kipsend-suppressed']], $this->ran);
        touch($this->dir . '/kipsend-suppressed.db');

        $this->assertStringContainsString('postmap not needed', $svc->suppressSync());
        $this->assertCount(1, $this->ran);

        // Any add through the app marks the list dirty, so the next sync runs even if the text came out identical.
        (new Suppressions($this->db))->add('b@dest.test', 'manual', 'test');
        $this->assertNotNull((new Settings($this->db))->get(SuppressMap::DIRTY_KEY));
        $this->assertStringContainsString('postmap ran', $svc->suppressSync());
        $this->assertCount(2, $this->ran);
        $this->assertNull((new Settings($this->db))->get(SuppressMap::DIRTY_KEY));
    }

    public function test_a_postmap_failure_keeps_the_dirty_flag_for_the_next_run(): void
    {
        $svc = $this->services('/usr/sbin/postmap');
        (new Suppressions($this->db))->add('b@dest.test', 'manual', 'test');
        $this->postmapCode = 1;
        try {
            $svc->suppressSync();
            $this->fail('expected a failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('postmap failed', $e->getMessage());
        }
        $this->assertNotNull((new Settings($this->db))->get(SuppressMap::DIRTY_KEY));
        $this->postmapCode = 0;
        touch($this->dir . '/kipsend-suppressed.db');
        $this->assertStringContainsString('postmap ran', $svc->suppressSync());
        $this->assertNull((new Settings($this->db))->get(SuppressMap::DIRTY_KEY));
    }

    public function test_every_suppression_change_marks_the_list_dirty(): void
    {
        $s = new Suppressions($this->db);
        $settings = new Settings($this->db);
        $s->add('a@dest.test', 'manual', 'test');
        $this->assertNotNull($settings->get(SuppressMap::DIRTY_KEY));
        $settings->delete(SuppressMap::DIRTY_KEY);
        $s->remove('a@dest.test');
        $this->assertNotNull($settings->get(SuppressMap::DIRTY_KEY));
    }

    public function test_the_hourly_cron_runs_the_sync(): void
    {
        $this->add('a@dest.test');
        $t = $this->services()->tasks();
        $this->assertArrayHasKey('suppress_map', $t['hourly']);
        $this->assertStringContainsString('1 addresses', $t['hourly']['suppress_map']());
    }

    public function test_retention_drops_stored_raw_copies_after_a_week_but_keeps_the_message(): void
    {
        $old = $this->msg($this->stamp(-8 * 86400));
        $new = $this->msg($this->stamp(-2 * 86400));
        $this->db->query("UPDATE messages SET raw_message = 'raw'");
        (new Retention($this->db))->run(30, $this->now);
        $this->assertNull($this->db->one('SELECT raw_message FROM messages WHERE id = ?', [$old])['raw_message']);
        $this->assertSame('raw', $this->db->one('SELECT raw_message FROM messages WHERE id = ?', [$new])['raw_message']);
        $this->assertSame(2, (int) $this->db->one('SELECT COUNT(*) n FROM messages')['n']);
    }

    public function test_the_export_reads_the_primary_key_in_order_without_a_sort_step(): void
    {
        $sql = [];
        $this->db->onQuery(function (string $q) use (&$sql): void { $sql[] = $q; });
        $this->map()->write($this->stamp());
        $this->db->onQuery(static fn () => null);
        $q = array_values(array_filter($sql, fn ($s) => str_contains($s, 'FROM suppressions')));
        $plan = implode("\n", array_column($this->db->all('EXPLAIN QUERY PLAN ' . $q[0], [$this->stamp()]), 'detail'));
        $this->assertStringNotContainsString('TEMP B-TREE', $plan);
    }

    public function test_addresses_are_written_once_and_in_sorted_order(): void
    {
        $this->add('B@x.test');
        $this->add('b@x.test ', null); // trailing space: unsafe, skipped
        $this->add('a@x.test');
        $this->add('Zed@x.test');
        $w = $this->map()->write($this->stamp());
        $this->assertSame(3, $w['count']);
        $this->assertSame(1, $w['skipped']);
        $body = (string) file_get_contents($w['path']);
        $this->assertLessThan(strpos($body, 'b@x.test'), strpos($body, 'a@x.test'));
        $this->assertLessThan(strpos($body, 'zed@x.test'), strpos($body, 'b@x.test'));
        $this->assertSame([], glob($this->dir . '/*.body*'), 'no scratch file left behind');
    }

    public function test_a_large_list_is_written_in_flat_memory(): void
    {
        $root = dirname(__DIR__, 2);
        $db = $this->spool . '/big.sqlite';
        $pdo = new \PDO('sqlite:' . $db);
        $pdo->exec('CREATE TABLE suppressions (email TEXT PRIMARY KEY, reason TEXT, source TEXT, dsn TEXT, detail TEXT, created_at TEXT, expires_at TEXT)');
        $pdo->exec('PRAGMA synchronous = OFF');
        $pdo->beginTransaction();
        $ins = $pdo->prepare("INSERT INTO suppressions (email, reason, source, created_at) VALUES (?, 'hard_bounce', 't', '2026-01-01 00:00:00')");
        for ($i = 0; $i < 120000; $i++) $ins->execute(["person-number-$i@some-long-destination-domain-name.test"]);
        $pdo->commit();
        $pdo = null;
        $script = 'require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . '$m = new App\\Mail\\SuppressMap(new Kip\\Database("sqlite:" . $argv[1]), $argv[2]);'
            . '$w = $m->write("2026-11-07 12:00:00"); $w2 = $m->write("2026-11-07 12:00:00");'
            . 'echo $w["count"], " ", var_export($w["changed"], true), " ", var_export($w2["changed"], true);';
        $cmd = [PHP_BINARY, '-d', 'memory_limit=24M', '-r', $script, $db, $this->spool . '/big'];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($p), $err);
        $this->assertSame('120000 true false', $out);
    }
}
