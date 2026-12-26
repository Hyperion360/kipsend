<?php // tests/Bounce/LogTailerTest.php
namespace App\Tests\Bounce;
use App\Mail\Bounce\LogTailer;

final class LogTailerTest extends BounceTestCase
{
    private string $dir;
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/kipsend-tail-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->log = $this->dir . '/mail.log';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) unlink($f);
        rmdir($this->dir);
    }

    private function tailer(?int $batch = null): LogTailer
    {
        return $batch === null
            ? new LogTailer($this->log, $this->db, $this->processor, $this->parser)
            : new LogTailer($this->log, $this->db, $this->processor, $this->parser, $batch);
    }

    private function drain(LogTailer $t): void { $t->run(true, fn() => false, function (): void { $this->fail('must not sleep with --once'); }); }

    private function delivery(string $qid, string $pid, string $ts = 'Nov  7 09:00:00'): string
    {
        return self::qmgr($qid, $pid, $ts) . "\n" . self::smtp($qid, 'a@dest.test', '2.0.0', 'sent', 'ok', $ts) . "\n";
    }

    public function test_once_reads_to_the_end_and_resumes_from_the_stored_offset(): void
    {
        $a = $this->message(1, 'a@dest.test');
        $b = $this->message(2, 'a@dest.test');
        file_put_contents($this->log, $this->delivery('Q00000001', $a));
        $this->drain($this->tailer());
        $this->assertSame('delivered', $this->statusOf($a));
        $this->assertSame(filesize($this->log), (int) $this->db->one('SELECT offset FROM log_offsets')['offset']);

        file_put_contents($this->log, $this->delivery('Q00000002', $b), FILE_APPEND);
        $this->drain($this->tailer());
        $this->assertSame('delivered', $this->statusOf($b));
        $this->assertSame(2, $this->rows('message_events'));
    }

    public function test_idle_run_returns_zero_and_does_not_write(): void
    {
        file_put_contents($this->log, '');
        $this->assertSame(0, $this->tailer()->step());
    }

    public function test_missing_file_is_not_an_error(): void
    {
        $this->assertSame(0, $this->tailer()->step());
    }

    public function test_a_half_written_line_waits_for_its_newline(): void
    {
        $a = $this->message(1, 'a@dest.test');
        $full = $this->delivery('Q00000001', $a);
        file_put_contents($this->log, substr($full, 0, -10));
        $this->drain($this->tailer());
        $this->assertSame('queued', $this->statusOf($a));
        file_put_contents($this->log, substr($full, -10), FILE_APPEND);
        $this->drain($this->tailer());
        $this->assertSame('delivered', $this->statusOf($a));
    }

    public function test_small_batches_still_read_everything(): void
    {
        $ids = [];
        $text = '';
        for ($i = 1; $i <= 5; $i++) { $ids[$i] = $this->message($i, 'a@dest.test'); $text .= $this->delivery(sprintf('Q%08d', $i), $ids[$i]); }
        file_put_contents($this->log, $text);
        $this->drain($this->tailer(3));
        foreach ($ids as $pid) $this->assertSame('delivered', $this->statusOf($pid));
    }

    /** @return list<int> the pauses (ms) taken while draining ten log lines in batches of four */
    private function pausesFor(int $pauseMs): array
    {
        $text = '';
        for ($i = 1; $i <= 5; $i++) $text .= $this->delivery(sprintf('Q%08d', $i), $this->message($i, 'a@dest.test'));
        file_put_contents($this->log, $text);
        $pauses = [];
        $t = new LogTailer($this->log, $this->db, $this->processor, $this->parser, 4, $pauseMs, function (int $ms) use (&$pauses): void { $pauses[] = $ms; });
        $this->drain($t);
        return $pauses;
    }

    public function test_a_pause_follows_each_full_batch_but_not_the_short_one(): void
    {
        $this->assertSame([50, 50], $this->pausesFor(50)); // 4 + 4 lines are full, the last 2 are short
    }

    public function test_a_zero_pause_never_sleeps(): void
    {
        $this->assertSame([], $this->pausesFor(0));
    }

    public function test_the_default_pause_is_fifty_milliseconds(): void
    {
        $this->assertSame(50, LogTailer::DEFAULT_BATCH_PAUSE_MS);
    }

    public function test_truncation_restarts_from_the_top(): void
    {
        $a = $this->message(1, 'a@dest.test');
        $b = $this->message(2, 'a@dest.test');
        file_put_contents($this->log, $this->delivery('Q00000001', $a, 'Nov  7 09:00:00') . str_repeat("Nov  7 09:00:00 mail1 postfix/smtpd[1]: connect from x\n", 20));
        $this->drain($this->tailer());
        $fh = fopen($this->log, 'c');
        ftruncate($fh, 0);
        fclose($fh);
        file_put_contents($this->log, $this->delivery('Q00000002', $b, 'Nov  7 10:00:00'));
        $this->drain($this->tailer());
        $this->assertSame('delivered', $this->statusOf($b));
    }

    public function test_rotation_finishes_the_old_file_then_reads_the_new_one(): void
    {
        $a = $this->message(1, 'a@dest.test');
        $b = $this->message(2, 'a@dest.test');
        $c = $this->message(3, 'a@dest.test');
        file_put_contents($this->log, $this->delivery('Q00000001', $a));
        $this->drain($this->tailer());
        // Lines written just before rotation, then the file is renamed and a fresh one starts.
        file_put_contents($this->log, $this->delivery('Q00000002', $b, 'Nov  7 09:30:00'), FILE_APPEND);
        rename($this->log, $this->log . '.1');
        file_put_contents($this->log, $this->delivery('Q00000003', $c, 'Nov  7 10:00:00'));
        $this->drain($this->tailer());
        $this->assertSame('delivered', $this->statusOf($b), 'tail of the rotated file');
        $this->assertSame('delivered', $this->statusOf($c), 'new file');
        $this->assertSame(3, $this->rows('message_events'));
        $this->assertSame(filesize($this->log), (int) $this->db->one('SELECT offset FROM log_offsets')['offset']);
    }

    public function test_rotation_without_a_dot_one_file_still_reads_the_new_file(): void
    {
        $a = $this->message(1, 'a@dest.test');
        $b = $this->message(2, 'a@dest.test');
        file_put_contents($this->log, $this->delivery('Q00000001', $a));
        $this->drain($this->tailer());
        unlink($this->log);
        file_put_contents($this->log, $this->delivery('Q00000002', $b, 'Nov  7 10:00:00'));
        $this->drain($this->tailer());
        $this->assertSame('delivered', $this->statusOf($b));
    }

    public function test_replaying_the_whole_file_after_losing_the_offset_double_counts_nothing(): void
    {
        $a = $this->message(1, 'a@dest.test');
        file_put_contents($this->log, $this->delivery('Q00000001', $a));
        $this->drain($this->tailer());
        $this->db->query('DELETE FROM log_offsets');
        $this->drain($this->tailer());
        $this->assertSame(1, $this->rows('message_events'));
        $this->assertSame(1, (int) $this->db->one('SELECT delivered FROM daily_stats')['delivered']);
    }

    public function test_no_transaction_is_left_open_between_steps(): void
    {
        $a = $this->message(1, 'a@dest.test');
        file_put_contents($this->log, $this->delivery('Q00000001', $a));
        $t = $this->tailer();
        $t->step();
        $this->assertSame(0, $this->db->transactionDepth());
        $slept = 0;
        $calls = 0;
        $t->run(false, function () use (&$calls): bool { return ++$calls > 2; }, function (int $s) use (&$slept): void { $slept += $s; $this->assertSame(0, $this->db->transactionDepth()); });
        $this->assertGreaterThan(0, $slept);
    }

    public function test_a_big_backlog_is_applied_in_small_transactions_each_saving_its_own_offset(): void
    {
        $text = '';
        $lineBytes = [];
        for ($i = 1; $i <= 600; $i++) {
            $line = self::qmgr(sprintf('Q%08d', $i), $this->message($i, 'a@dest.test')) . "\n";
            $text .= $line;
            $lineBytes[] = strlen($line);
        }
        file_put_contents($this->log, $text);
        $commits = 0;
        $this->db->onQuery(function (string $q) use (&$commits): void { if (str_contains($q, 'INSERT INTO log_offsets')) $commits++; });

        $this->assertSame(500, $this->tailer()->step(), 'the default is 500 lines per transaction');
        $this->assertSame(array_sum(array_slice($lineBytes, 0, 500)), (int) $this->db->one('SELECT offset FROM log_offsets')['offset'], 'offset committed with that batch');
        $this->assertSame(100, $this->tailer()->step());
        $this->assertSame(2, $commits);
    }

    private function caughtUpAt(): ?string { return (new \App\Ops\Settings($this->db))->get(LogTailer::CAUGHT_UP_KEY); }

    public function test_reaching_the_end_of_the_log_is_noted_at_most_once_a_minute(): void
    {
        $now = 1_800_000_000;
        $t = new LogTailer($this->log, $this->db, $this->processor, $this->parser, clock: function () use (&$now) { return $now; });
        file_put_contents($this->log, $this->delivery('Q00000001', $this->message(1, 'a@dest.test')));

        $t->step();
        $this->assertSame('1800000000', $this->caughtUpAt());
        $now += 59;
        $t->step();
        $this->assertSame('1800000000', $this->caughtUpAt());
        $now += 1;
        $t->step();
        $this->assertSame('1800000060', $this->caughtUpAt());
    }

    public function test_a_reader_with_lines_still_to_read_has_not_caught_up(): void
    {
        file_put_contents($this->log, $this->delivery('Q00000001', $this->message(1, 'a@dest.test')));
        $t = $this->tailer(1);

        $t->step();
        $this->assertNull($this->caughtUpAt());
        $t->step();
        $this->assertNotNull($this->caughtUpAt());
    }

    public function test_a_log_that_is_not_there_is_not_caught_up_with(): void
    {
        $this->tailer()->step();
        $this->assertNull($this->caughtUpAt());
    }
}
