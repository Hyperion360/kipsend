<?php // tests/Bounce/BinTest.php
namespace App\Tests\Bounce;
use PHPUnit\Framework\TestCase;

/** The two executables, run for real against a throwaway data directory. */
final class BinTest extends TestCase
{
    private string $dir;
    private string $php;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-bin-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->php = PHP_BINARY;
    }

    protected function tearDown(): void
    {
        // The command line writes the bounce list into a postfix/ folder, so this has to go down.
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /** @return array{0:int,1:string} */
    private function exec(string $script, array $args, string $stdin = ''): array
    {
        $cmd = array_merge([$this->php, dirname(__DIR__, 2) . "/bin/$script"], $args);
        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['KIP_DATA_DIR' => $this->dir, 'PATH' => getenv('PATH')]);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    private function db(): \PDO { return new \PDO('sqlite:' . $this->dir . '/data.sqlite'); }

    public function test_suppress_sync_writes_the_table_and_skips_postmap_when_unconfigured(): void
    {
        [$code, $out] = $this->exec('kipsend', ['key:create', 'x']); // creates the schema in the throwaway directory
        $this->db()->exec("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('a@dest.test','manual','t','2026-01-01 00:00:00')");
        [$code, $out] = $this->exec('kipsend', ['suppress:sync']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('postmap skipped', $out);
        $this->assertStringContainsString('a@dest.test REJECT 5.7.1 Recipient suppressed by policy', (string) file_get_contents($this->dir . '/postfix/kipsend-suppressed'));
        array_map('unlink', glob($this->dir . '/postfix/*') ?: []);
        @rmdir($this->dir . '/postfix');
    }

    public function test_logd_once_processes_the_fixture_and_exits_zero(): void
    {
        [$code, $out] = $this->exec('kipsend-logd', ['--once', __DIR__ . '/../fixtures/postfix-mail.log']);
        $this->assertSame(0, $code, $out);
        $this->assertSame(1, (int) $this->db()->query('SELECT COUNT(*) FROM log_offsets')->fetchColumn());
        $this->assertSame(filesize(__DIR__ . '/../fixtures/postfix-mail.log'), (int) $this->db()->query('SELECT offset FROM log_offsets')->fetchColumn());
    }

    public function test_logd_rejects_unknown_options(): void
    {
        [$code] = $this->exec('kipsend-logd', ['--bogus']);
        $this->assertSame(2, $code);
    }

    public function test_cron_opens_and_migrates_the_database_only_when_given_a_task(): void
    {
        [$code, $out] = $this->exec('kipsend-cron', []);
        $this->assertSame([2, "usage: kipsend-cron hourly|sixhourly|daily\n"], [$code, $out]);
        $this->assertFileDoesNotExist($this->dir . '/data.sqlite');

        [$code, $out] = $this->exec('kipsend-cron', ['nonsense']);
        $this->assertSame([2, "unknown task 'nonsense' (use: hourly, sixhourly, daily)\n"], [$code, $out]);
        $this->assertGreaterThan(0, (int) $this->db()->query('SELECT COUNT(*) FROM _migrations')->fetchColumn());
    }

    public function test_webhooks_once_sends_what_is_due_and_exits_zero(): void
    {
        [$code, $out] = $this->exec('kipsend-webhooks', ['--bogus']);
        $this->assertSame(2, $code, $out);
        $this->assertFileDoesNotExist($this->dir . '/data.sqlite');

        [$code, $out] = $this->exec('kipsend-webhooks', ['--once']);
        $this->assertSame([0, ''], [$code, $out]);
        $this->assertSame(0, (int) $this->db()->query('SELECT COUNT(*) FROM webhook_deliveries')->fetchColumn());
    }

    public function test_webhooks_exits_cleanly_on_sigint(): void
    {
        $this->exec('kipsend-webhooks', ['--once']); // creates the schema
        // Old enough to be purged, which the daemon does on its first pass.
        $this->db()->exec("INSERT INTO webhook_events (public_id, event, payload, created_at, fanned_out_at) VALUES ('evt_old','webhook.test','{}','2000-01-01 00:00:00','2000-01-01 00:00:00')");
        $this->assertStopsCleanly(['kipsend-webhooks'], SIGINT,
            fn (): bool => (int) $this->db()->query('SELECT COUNT(*) FROM webhook_events')->fetchColumn() === 0);
    }

    public function test_logd_exits_cleanly_on_sigterm(): void
    {
        $this->exec('kipsend-webhooks', ['--once']); // creates the schema
        $log = $this->dir . '/idle.log';
        file_put_contents($log, "Jan  1 00:00:00 mail postfix/qmgr[1]: nothing to record\n");
        $this->assertStopsCleanly(['kipsend-logd', $log], SIGTERM,
            fn (): bool => (int) $this->db()->query('SELECT COUNT(*) FROM log_offsets')->fetchColumn() === 1);
    }

    /**
     * Signals a daemon once it has done its first piece of work, and expects a clean exit. Starting takes
     * as long as the machine is busy, so a fixed wait can signal it before it is ready to be told to stop.
     */
    private function assertStopsCleanly(array $args, int $signal, callable $working): void
    {
        if (!function_exists('pcntl_signal')) $this->markTestSkipped('pcntl not available');
        $cmd = array_merge([$this->php, dirname(__DIR__, 2) . '/bin/' . array_shift($args)], $args);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['KIP_DATA_DIR' => $this->dir, 'PATH' => getenv('PATH')]);
        try {
            $deadline = microtime(true) + 60;
            while (!$working()) {
                if (!proc_get_status($p)['running']) $this->fail('daemon ended early: ' . stream_get_contents($pipes[2]));
                if (microtime(true) > $deadline) $this->fail('daemon never started work');
                usleep(20_000);
            }
            proc_terminate($p, $signal);
            $deadline = microtime(true) + 5;
            do {
                $status = proc_get_status($p);
                if (!$status['running']) break;
                usleep(100_000);
            } while (microtime(true) < $deadline);
            $this->assertFalse($status['running'], 'daemon did not stop within 5 seconds');
            $this->assertSame(0, $status['exitcode']);
        } finally {
            if (proc_get_status($p)['running']) proc_terminate($p, SIGKILL);
            proc_close($p);
        }
    }

    public function test_ingest_bounce_exits_zero_on_garbage_and_on_a_forged_report(): void
    {
        [$code] = $this->exec('ingest-bounce', ['bounce+msg_000000000000000000000001@bounces.example.com'], "not an email at all\n");
        $this->assertSame(0, $code);
        [$code] = $this->exec('ingest-bounce', [], '');
        $this->assertSame(0, $code);
    }

    public function test_the_pipe_scripts_swallow_an_oversized_message_without_dying(): void
    {
        $big = "Subject: x\n\n" . str_repeat('A', 12_000_000);
        [$code, $out] = $this->exec('ingest-bounce', ['bounce+msg_000000000000000000000001@bounces.example.com'], $big);
        $this->assertSame(0, $code, $out);
        [$code, $out] = $this->exec('ingest-unsubscribe', ['unsubscribe+nonsense@bounces.example.com'], $big);
        $this->assertSame(0, $code, $out);
    }

    /** With attachments on, a bounce that returns the whole original is larger than the bytes read. */
    public function test_ingest_bounce_records_a_bounce_longer_than_the_read_limit(): void
    {
        [$code, $out] = $this->exec('kipsend', ['domain:add', 'example.com', 'bounces.example.com']);
        $this->assertSame(0, $code, $out);
        $pid = 'msg_' . str_repeat('2', 24);
        $this->db()->exec("INSERT INTO messages (public_id, domain_id, message_id, from_email, to_email, subject, status, size, created_at, updated_at)
            VALUES ('$pid',1,'$pid@example.com','hi@example.com','ghost@dest.test','s','delivered',1,'2026-11-07','2026-11-07')");
        $raw = str_replace(['{{PID}}', '{{TO}}'], [$pid, 'ghost@dest.test'], (string) file_get_contents(__DIR__ . '/../fixtures/dsn-user-unknown.eml'));
        $raw = str_replace('--BOUNDARY_dsn_1--', str_repeat(str_repeat('A', 76) . "\n", 150_000) . '--BOUNDARY_dsn_1--', $raw);
        [$code, $out] = $this->exec('ingest-bounce', ["bounce+$pid@bounces.example.com"], $raw);
        $this->assertSame(0, $code, $out);
        $this->assertSame('ghost@dest.test', $this->db()->query('SELECT email FROM suppressions')->fetchColumn());
    }

    /** A DMARC report has to arrive whole: a cut one must store nothing. */
    public function test_ingest_bounce_stores_nothing_from_an_oversized_dmarc_report(): void
    {
        [$code, $out] = $this->exec('kipsend', ['domain:add', 'example.com', 'bounces.example.com']);
        $this->assertSame(0, $code, $out);
        $xml = '<feedback><report_metadata><org_name>R</org_name><report_id>big1</report_id><date_range><begin>1793836800</begin><end>1793923199</end></date_range></report_metadata>'
            . '<policy_published><domain>example.com</domain><p>none</p></policy_published><record><row><source_ip>192.0.2.1</source_ip><count>3</count>'
            . '<policy_evaluated><disposition>none</disposition><dkim>pass</dkim><spf>pass</spf></policy_evaluated></row><identifiers><header_from>example.com</header_from></identifiers></record></feedback>';
        $mail = "Subject: Report\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nContent-Type: text/xml; name=\"r.xml\"\r\n\r\n$xml\r\n"
            . "--b\r\nContent-Type: text/plain\r\n\r\n" . str_repeat('A', 6_000_000) . "\r\n--b--\r\n";
        [$code, $out] = $this->exec('ingest-bounce', ['dmarc@bounces.example.com'], $mail);
        $this->assertSame(0, $code, $out);
        $this->assertSame(0, (int) $this->db()->query('SELECT COUNT(*) FROM dmarc_reports')->fetchColumn());
    }

    /** The migrator wraps the database error, as when two deliveries race to create the schema. Postfix must retry. */
    public function test_ingest_bounce_asks_for_a_retry_when_a_migration_fails(): void
    {
        $this->db()->exec('CREATE TABLE domains (marker TEXT)'); // the table exists but no migration is recorded
        [$code, $out] = $this->exec('ingest-bounce', ['bounce+msg_000000000000000000000001@bounces.example.com'], "Subject: x\n\nbody\n");
        $this->assertSame(75, $code, $out);
        $this->assertSame("ingest-bounce: db_unavailable RuntimeException\n", $out);
    }

    public function test_ingest_unsubscribe_asks_for_a_retry_when_a_migration_fails(): void
    {
        $this->db()->exec('CREATE TABLE domains (marker TEXT)');
        [$code, $out] = $this->exec('ingest-unsubscribe', ['unsubscribe+abc@bounces.example.com'], "Subject: x\n\nbody\n");
        $this->assertSame(75, $code, $out);
        $this->assertSame("ingest-unsubscribe: db_unavailable RuntimeException\n", $out);
    }

    public function test_a_boundary_bomb_is_survived_inside_the_memory_limit(): void
    {
        $bomb = "Content-Type: multipart/report; report-type=delivery-status; boundary=b\n\n" . str_repeat("--b\n", 1_200_000);
        [$code, $out] = $this->exec('ingest-bounce', ['bounce+msg_000000000000000000000001@bounces.example.com'], $bomb);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('memory', $out);
    }

    public function test_made_up_names_spread_over_many_parts_are_survived_too(): void
    {
        $block = '';
        for ($i = 0; strlen($block) < 260_000; $i++) $block .= base_convert((string) $i, 10, 36) . ":\n";
        $mail = "Content-Type: multipart/report; boundary=b\n\n" . str_repeat("--b\n{$block}\nx\n", 18) . "--b--\n";
        foreach (['bounce+msg_000000000000000000000001@bounces.example.com', 'dmarc@bounces.example.com'] as $to) {
            [$code, $out] = $this->exec('ingest-bounce', [$to], $mail);
            $this->assertSame(0, $code, "$to: $out");
        }
    }

    /** Anyone can mail these addresses, and a script that dies is retried for days while the bounce goes unrecorded. */
    public function test_a_header_block_of_made_up_names_is_survived_inside_the_memory_limit(): void
    {
        $mail = '';
        for ($i = 0; strlen($mail) < 4_900_000; $i++) $mail .= base_convert((string) $i, 10, 36) . ":\n";
        foreach (['bounce+msg_000000000000000000000001@bounces.example.com', 'dmarc@bounces.example.com'] as $to) {
            [$code, $out] = $this->exec('ingest-bounce', [$to], $mail);
            $this->assertSame(0, $code, "$to: $out");
        }
    }

    /** Postfix logs a pipe script's stderr, so it must never carry exception text (paths, SQL, addresses). */
    public function test_the_ingest_scripts_log_only_the_exception_class_when_the_database_is_unusable(): void
    {
        file_put_contents($this->dir . '/data.sqlite', 'SECRET-MARKER this is not a sqlite database, padded to be longer than a header ' . str_repeat('x', 200));
        foreach (['ingest-bounce' => 'bounce+msg_000000000000000000000001@bounces.example.com', 'ingest-unsubscribe' => 'unsubscribe+nonsense@bounces.example.com'] as $script => $to) {
            [$code, $out] = $this->exec($script, [$to], "Subject: x\n\nbody\n");
            $this->assertSame(75, $code, $out);
            $this->assertSame("$script: db_unavailable PDOException\n", $out);
        }
    }

    public function test_ingest_bounce_stores_a_gzipped_dmarc_report(): void
    {
        [$code, $out] = $this->exec('kipsend', ['domain:add', 'example.com', 'bounces.example.com']);
        $this->assertSame(0, $code, $out);
        $xml = '<?xml version="1.0" encoding="UTF-8"?><feedback><report_metadata><org_name>Receiver Inc</org_name><report_id>bin1</report_id>'
            . '<date_range><begin>1793836800</begin><end>1793923199</end></date_range></report_metadata>'
            . '<policy_published><domain>example.com</domain><p>none</p></policy_published>'
            . '<record><row><source_ip>192.0.2.1</source_ip><count>3</count><policy_evaluated><disposition>none</disposition><dkim>pass</dkim><spf>fail</spf></policy_evaluated></row>'
            . '<identifiers><header_from>example.com</header_from></identifiers></record></feedback>';
        $mail = "From: r@receiver.test\r\nSubject: Report\r\nMIME-Version: 1.0\r\nContent-Type: application/gzip; name=\"r.xml.gz\"\r\n"
            . "Content-Disposition: attachment; filename=\"r.xml.gz\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode((string) gzencode($xml)));
        [$code, $out] = $this->exec('ingest-bounce', ['dmarc@bounces.example.com'], $mail);
        $this->assertSame(0, $code, $out);
        $this->assertSame(1, (int) $this->db()->query('SELECT COUNT(*) FROM dmarc_reports')->fetchColumn());
        $this->assertSame(1, (int) $this->db()->query('SELECT COUNT(*) FROM dmarc_rows')->fetchColumn());
    }

    public function test_ingest_bounce_handles_a_signed_unsubscribe(): void
    {
        $run = function (string $to): int {
            $p = proc_open([$this->php, dirname(__DIR__, 2) . '/bin/ingest-bounce', $to], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
                ['KIP_DATA_DIR' => $this->dir, 'KIPSEND_SECRET' => 'bin-secret', 'PATH' => (string) getenv('PATH')]);
            fwrite($pipes[0], "Subject: x\n\nbody\n");
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            return proc_close($p);
        };
        $this->assertSame(0, $run('unsubscribe+garbage@bounces.example.com')); // creates the schema
        $pid = 'msg_' . str_repeat('1', 24);
        $this->db()->exec("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01')");
        $this->db()->exec("INSERT INTO messages (public_id, domain_id, message_id, from_email, to_email, subject, status, size, created_at, updated_at)
            VALUES ('$pid',1,'$pid@example.com','hi@example.com','reader@dest.test','s','delivered',1,'2026-11-07','2026-11-07')");
        // Right shape, wrong key: Postfix lets it in, the signature check must not.
        $forged = (new \App\Mail\UnsubscribeTokens('other-secret'))->sign($pid);
        $this->assertSame(0, $run("unsubscribe+$forged@bounces.example.com"));
        $this->assertSame(0, (int) $this->db()->query('SELECT COUNT(*) FROM suppressions')->fetchColumn());
        $token = (new \App\Mail\UnsubscribeTokens('bin-secret'))->sign($pid);
        $this->assertSame(0, $run("unsubscribe+$token@bounces.example.com"));
        $this->assertSame('reader@dest.test', $this->db()->query('SELECT email FROM suppressions')->fetchColumn());
    }
}
