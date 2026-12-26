<?php // tests/Dmarc/DmarcIngestTest.php
namespace App\Tests\Dmarc;
use App\Mail\Dmarc\{DmarcIngest, ReportArchive};
use App\Ops\Retention;
use App\Tests\Ops\OpsTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DmarcIngestTest extends OpsTestCase
{
    private DmarcIngest $ingest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ingest = new DmarcIngest($this->db, fn() => $this->now);
    }

    private function xml(string $id = 'r1', string $domain = 'example.com', int $records = 2, string $org = 'Receiver Inc'): string
    {
        $rec = '';
        for ($i = 0; $i < $records; $i++) $rec .= $this->record('192.0.2.' . ($i % 250 + 1), '3');
        return $this->doc($rec, $id, $domain, $org);
    }

    private function record(string $ip, string $count): string
    {
        return '<record><row><source_ip>' . $ip . '</source_ip><count>' . $count . '</count><policy_evaluated>'
            . '<disposition>none</disposition><dkim>pass</dkim><spf>fail</spf></policy_evaluated></row>'
            . '<identifiers><header_from>example.com</header_from></identifiers></record>';
    }

    private function doc(string $records, string $id = 'r1', string $domain = 'example.com', string $org = 'Receiver Inc'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><feedback><report_metadata><org_name>' . $org . '</org_name><report_id>' . $id
            . '</report_id><date_range><begin>1793836800</begin><end>1793923199</end></date_range></report_metadata>'
            . '<policy_published><domain>' . $domain . '</domain><p>none</p></policy_published>' . $records . '</feedback>';
    }

    private function mail(string $bytes, string $type = 'application/xml', string $name = 'report.xml'): string
    {
        return "From: r@receiver.test\r\nSubject: Report\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n"
            . "--b\r\nContent-Type: text/plain\r\n\r\nSee attached.\r\n--b\r\nContent-Type: $type\r\n"
            . "Content-Disposition: attachment; filename=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($bytes)) . "--b--\r\n";
    }

    /** @param array<string,string> $entries */
    private function zip(array $entries): string
    {
        $f = tempnam(sys_get_temp_dir(), 'dmz');
        $z = new \ZipArchive();
        $z->open($f, \ZipArchive::OVERWRITE);
        foreach ($entries as $n => $b) $z->addFromString($n, $b);
        $z->close();
        $bytes = (string) file_get_contents($f);
        unlink($f);
        return $bytes;
    }

    private function send(string $raw, string $to = 'dmarc@bounces.example.com'): string { return $this->ingest->handle($raw, $to); }

    /** @return array{int,int} reports, rows */
    private function stored(): array
    {
        return [(int) $this->db->one('SELECT COUNT(*) n FROM dmarc_reports')['n'], (int) $this->db->one('SELECT COUNT(*) n FROM dmarc_rows')['n']];
    }

    private function assertRejected(string $why, string $raw, string $to = 'dmarc@bounces.example.com'): void
    {
        $before = $this->stored();
        $this->assertSame($why, $this->send($raw, $to));
        $this->assertSame($before, $this->stored());
    }

    private function seedReport(string $receivedAt, string $id, int $rows = 0): int
    {
        $this->db->query("INSERT INTO dmarc_reports (domain_id, org_name, report_id, begin_at, end_at, policy, received_at) VALUES (1,'Seed',?,?,?,'none',?)",
            [$id, $receivedAt, $receivedAt, $receivedAt]);
        $pk = (int) $this->db->lastInsertId();
        if ($rows > 0) {
            $this->db->query("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < $rows)
                INSERT INTO dmarc_rows (report_pk, domain_id, source_ip, count, disposition, dkim, spf, header_from)
                SELECT $pk, 1, '192.0.2.1', 1, 'none', 'pass', 'pass', 'example.com' FROM n");
        }
        return $pk;
    }

    /** @return list<array<string,mixed>> */
    private function rowsOf(string $reportId): array
    {
        return $this->db->all('SELECT r.source_ip, r.count, r.disposition, r.dkim, r.spf, r.header_from FROM dmarc_rows r
            JOIN dmarc_reports p ON p.id = r.report_pk WHERE p.report_id = ? ORDER BY r.id', [$reportId]);
    }

    public function test_plain_gzip_and_zip_store_the_same_rows(): void
    {
        $this->assertSame('recorded', $this->send($this->mail($this->xml('plain'))));
        $this->assertSame('recorded', $this->send($this->mail(gzencode($this->xml('gz')), 'application/gzip', 'x.xml.gz')));
        $this->assertSame('recorded', $this->send($this->mail($this->zip(['x.xml' => $this->xml('zip')]), 'application/zip', 'x.zip')));

        $this->assertSame([3, 6], $this->stored());
        $plain = $this->rowsOf('plain');
        $this->assertEquals([
            ['source_ip' => '192.0.2.1', 'count' => 3, 'disposition' => 'none', 'dkim' => 'pass', 'spf' => 'fail', 'header_from' => 'example.com'],
            ['source_ip' => '192.0.2.2', 'count' => 3, 'disposition' => 'none', 'dkim' => 'pass', 'spf' => 'fail', 'header_from' => 'example.com'],
        ], $plain);
        $this->assertSame($plain, $this->rowsOf('gz'));
        $this->assertSame($plain, $this->rowsOf('zip'));
        $this->assertSame(['4c0000201', '4c0000202'], array_column($this->db->all('SELECT DISTINCT source_sort FROM dmarc_rows ORDER BY source_sort'), 'source_sort'));

        $report = $this->db->one("SELECT * FROM dmarc_reports WHERE report_id = 'plain'");
        $this->assertSame(1, (int) $report['domain_id']);
        $this->assertSame('Receiver Inc', $report['org_name']);
        $this->assertSame('none', $report['policy']);
        $this->assertSame(gmdate('Y-m-d H:i:s', 1793836800), $report['begin_at']);
        $this->assertSame(gmdate('Y-m-d H:i:s', 1793923199), $report['end_at']);
        $this->assertSame($this->stamp(), $report['received_at']);
        $this->assertSame([1], array_values(array_unique(array_map('intval', array_column($this->db->all('SELECT domain_id FROM dmarc_rows'), 'domain_id')))));
    }

    public function test_a_message_whose_whole_body_is_the_gzip_is_recorded(): void
    {
        $raw = "From: r@receiver.test\r\nMIME-Version: 1.0\r\nContent-Type: application/gzip\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode(gzencode($this->xml())));
        $this->assertSame('recorded', $this->send($raw));
        $this->assertSame([1, 2], $this->stored());
    }

    public function test_a_default_namespace_is_accepted(): void
    {
        $doc = str_replace('<feedback>', '<feedback xmlns="urn:ietf:params:xml:ns:dmarc-2.0">', $this->xml());
        $this->assertSame('recorded', $this->send($this->mail($doc)));
        $this->assertSame([1, 2], $this->stored());
    }

    public function test_a_gzip_bomb_is_refused(): void
    {
        $big = str_repeat(' ', 50_000_000);
        $bomb = gzencode($big);
        unset($big);
        $raw = $this->mail($bomb, 'application/gzip', 'x.xml.gz');
        $this->assertNull(ReportArchive::xml($raw));
        $this->assertRejected('ignored: no report', $raw);
    }

    public function test_the_size_cap_is_exact_for_plain_gzip_and_zip(): void
    {
        $max = str_repeat(' ', ReportArchive::MAX_BYTES);
        $over = $max . ' ';
        $this->assertSame($max, ReportArchive::xml($this->mail(gzencode($max), 'application/gzip', 'x.xml.gz')));
        $this->assertNull(ReportArchive::xml($this->mail(gzencode($over), 'application/gzip', 'x.xml.gz')));
        $this->assertSame($max, ReportArchive::xml($this->mail($this->zip(['x.xml' => $max]), 'application/zip', 'x.zip')));
        $this->assertNull(ReportArchive::xml($this->mail($this->zip(['x.xml' => $over]), 'application/zip', 'x.zip')));
        $this->assertNull(ReportArchive::xml($this->mail($over)));
    }

    public function test_a_report_is_found_by_filename_alone(): void
    {
        $raw = $this->mail(gzencode($this->xml()), 'application/octet-stream', 'REPORT.XML.GZ');
        $this->assertSame('recorded', $this->send($raw));
    }

    public function test_truncated_gzip_is_refused(): void
    {
        $this->assertRejected('ignored: no report', $this->mail(substr(gzencode($this->xml()), 0, -10), 'application/gzip', 'x.xml.gz'));
    }

    public function test_a_zip_with_two_entries_is_refused_and_no_temp_file_is_left(): void
    {
        $before = glob(sys_get_temp_dir() . '/dmarc*') ?: [];
        $this->assertRejected('ignored: no report', $this->mail($this->zip(['a.xml' => $this->xml('a'), 'b.xml' => $this->xml('b')]), 'application/zip', 'x.zip'));
        $this->assertRejected('ignored: no report', $this->mail("PK\x03\x04 not a zip at all", 'application/zip', 'x.zip'));
        $this->assertSame($before, glob(sys_get_temp_dir() . '/dmarc*') ?: []);
    }

    private function withDoctype(): string
    {
        return str_replace('?><feedback>', '?><!DOCTYPE feedback [<!ENTITY x "y">]><feedback>', $this->xml());
    }

    private function utf16(string $doc): string
    {
        return "\xFF\xFE" . mb_convert_encoding(str_replace('UTF-8', 'UTF-16', $doc), 'UTF-16LE', 'UTF-8');
    }

    public function test_a_doctype_is_refused(): void
    {
        $this->assertStringContainsString('<!DOCTYPE', $this->withDoctype());
        $this->assertRejected('ignored: not a report', $this->mail($this->withDoctype()));
    }

    public function test_a_doctype_in_utf16_is_refused(): void
    {
        $this->assertRejected('ignored: not a report', $this->mail($this->utf16($this->withDoctype())));
        // The same document without the DOCTYPE is read, so the refusal above is the doctype check.
        $this->assertSame('recorded', $this->send($this->mail($this->utf16($this->xml()))));
    }

    public function test_more_than_5000_records_are_refused(): void
    {
        $this->assertRejected('ignored: not a report', $this->mail($this->xml(records: 5001)));
        $this->assertSame('recorded', $this->send($this->mail($this->xml(records: 5000))));
        $this->assertSame([1, 5000], $this->stored());
    }

    /** @return array<string,array{string,string}> */
    public static function missingFields(): array
    {
        return [
            'org_name' => ['<org_name>Receiver Inc</org_name>', '<org_name> </org_name>'],
            'report_id' => ['<report_id>r1</report_id>', ''],
            'begin' => ['<begin>1793836800</begin>', '<begin>soon</begin>'],
            'end too long' => ['<end>1793923199</end>', '<end>17939231990</end>'],
            'domain' => ['<domain>example.com</domain>', ''],
            'root' => ['<feedback>', '<other>'],
        ];
    }

    #[DataProvider('missingFields')]
    public function test_a_report_without_a_required_field_is_refused(string $from, string $to): void
    {
        $doc = str_replace($from, $to, $this->xml());
        if ($from === '<feedback>') $doc = str_replace('</feedback>', '</other>', $doc);
        $this->assertRejected('ignored: not a report', $this->mail($doc));
    }

    public function test_an_unknown_domain_is_refused(): void
    {
        $this->assertRejected('ignored: unknown domain', $this->mail($this->xml(domain: 'other.test')));
    }

    public function test_the_published_domain_is_matched_without_case_or_trailing_dot(): void
    {
        $this->assertSame('recorded', $this->send($this->mail($this->xml(domain: 'Example.COM.'))));
    }

    public function test_the_recipient_host_must_be_the_domains_bounce_host(): void
    {
        $this->assertRejected('ignored: wrong bounce host', $this->mail($this->xml()), 'dmarc@bounces.other.test');
        $this->assertSame('recorded', $this->send($this->mail($this->xml()), '<dmarc@BOUNCES.example.com>'));
    }

    public function test_the_same_report_twice_is_stored_once(): void
    {
        $this->assertSame('recorded', $this->send($this->mail($this->xml())));
        $this->assertRejected('ignored: duplicate', $this->mail($this->xml()));
    }

    public function test_the_51st_report_of_a_day_is_refused(): void
    {
        for ($i = 0; $i < 50; $i++) $this->seedReport($this->stamp(-3600), "s$i");
        $this->assertRejected('ignored: daily report limit', $this->mail($this->xml()));
        $this->db->query('UPDATE dmarc_reports SET received_at = ?', [$this->stamp(-25 * 3600)]);
        $this->assertSame('recorded', $this->send($this->mail($this->xml())));
    }

    public function test_a_report_that_would_pass_20000_rows_in_a_day_is_refused(): void
    {
        $this->seedReport($this->stamp(-3600), 'seed', 19999);
        $this->assertRejected('ignored: daily row limit', $this->mail($this->xml(records: 2)));
        $this->assertSame('recorded', $this->send($this->mail($this->xml(records: 1))));
        $this->assertSame([2, 20000], $this->stored());
    }

    public function test_bad_records_are_skipped_and_the_rest_stored(): void
    {
        $records = $this->record('not-an-ip', '3') . $this->record('192.0.2.1', '-1') . $this->record('192.0.2.2', '1.5')
            . $this->record('192.0.2.3', '100000001') . $this->record('2001:db8::1', '100000000') . $this->record('192.0.2.4', '0');
        $this->assertSame('recorded', $this->send($this->mail($this->doc($records))));
        $this->assertSame(['2001:db8::1', '192.0.2.4'], array_column($this->rowsOf('r1'), 'source_ip'));
        $this->assertSame([100000000, 0], array_map('intval', array_column($this->rowsOf('r1'), 'count')));
    }

    public function test_long_strings_are_cut_to_255(): void
    {
        $this->assertSame('recorded', $this->send($this->mail($this->xml(org: str_repeat('a', 300)))));
        $this->assertSame(str_repeat('a', 255), $this->db->one('SELECT org_name FROM dmarc_reports')['org_name']);
    }

    public function test_result_fields_are_cut_to_16_bytes(): void
    {
        $record = '<record><row><source_ip>192.0.2.1</source_ip><count>1</count><policy_evaluated><disposition>' . str_repeat('a', 300)
            . '</disposition><dkim>' . str_repeat('é', 20) . '</dkim><spf>' . str_repeat('a', 15) . 'é</spf></policy_evaluated></row>'
            . '<identifiers><header_from>' . str_repeat('h', 300) . '</header_from></identifiers></record>';
        $this->assertSame('recorded', $this->send($this->mail($this->doc($record))));
        $row = $this->rowsOf('r1')[0];
        $this->assertSame(
            [str_repeat('a', 16), str_repeat('é', 8), str_repeat('a', 15), str_repeat('h', 255)],
            [$row['disposition'], $row['dkim'], $row['spf'], $row['header_from']]
        );
    }

    public function test_an_oversized_message_is_refused(): void
    {
        $this->assertRejected('ignored: too large', str_pad($this->mail($this->xml()), 5_000_001, "\n"));
    }

    /** @return array<string,array{string,bool}> raw input, whether to wrap it as an attachment */
    public static function junk(): array
    {
        $noise = str_repeat("\x00\xff\x13\x80<>&\n", 200);
        return [
            'empty' => ['', false],
            'noise' => [$noise, false],
            'empty attachment' => ['', true],
            'noise attachment' => [$noise, true],
            'broken gzip' => ["\x1f\x8b" . $noise, true],
            'broken zip' => ["PK\x03\x04" . $noise, true],
            'broken xml' => ['<feedback><report_metadata>', true],
        ];
    }

    #[DataProvider('junk')]
    public function test_junk_is_ignored_without_a_warning(string $bytes, bool $attach): void
    {
        set_error_handler(static function (int $no, string $message): bool {
            if ((error_reporting() & $no) === 0) return false; // silenced with @
            throw new \ErrorException($message, 0, $no);
        });
        try {
            $result = $this->send($attach ? $this->mail($bytes) : $bytes);
        } finally {
            restore_error_handler();
        }
        $this->assertStringStartsWith('ignored: ', $result);
        $this->assertSame([0, 0], $this->stored());
    }

    public function test_a_database_failure_is_not_swallowed(): void
    {
        $this->db->query('DROP TABLE dmarc_rows');
        $this->expectException(\PDOException::class);
        $this->send($this->mail($this->xml()));
    }

    #[DataProvider('windows')]
    public function test_retention_drops_reports_older_than_90_days_whatever_the_window(int $days): void
    {
        $this->seedReport($this->stamp(-91 * 86400), 'old', 1);
        $this->seedReport($this->stamp(-89 * 86400), 'young', 1);
        (new Retention($this->db))->run($days, $this->now);
        $this->assertSame(['young'], array_column($this->db->all('SELECT report_id FROM dmarc_reports'), 'report_id'));
        $this->assertSame([1, 1], $this->stored());
        $this->assertCount(1, $this->rowsOf('young'));
    }

    /** @return array<string,array{int}> */
    public static function windows(): array { return ['30 days' => [30], '365 days' => [365]]; }

    public function test_the_dmarc_tables_can_be_rolled_back_and_made_again(): void
    {
        $migration = require dirname(__DIR__, 2) . '/app/migrations/142_create_dmarc_tables.php';
        $tables = fn(): array => array_column($this->db->all("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'dmarc%' ORDER BY name"), 'name');
        $migration->down($this->db);
        $this->assertSame([], $tables());
        $migration->up($this->db);
        $this->assertSame(['dmarc_reports', 'dmarc_rows'], $tables());
    }
}
