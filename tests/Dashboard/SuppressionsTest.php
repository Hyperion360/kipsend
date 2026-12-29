<?php // tests/Dashboard/SuppressionsTest.php
namespace App\Tests\Dashboard;
use App\Mail\Suppressions;

final class SuppressionsTest extends DashboardTestCase
{
    private function emails(): array
    {
        return array_column($this->db->all('SELECT email FROM suppressions ORDER BY email'), 'email');
    }

    private function upload(string $csv): \Kip\Http\Response
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ks-csv');
        file_put_contents($tmp, $csv);
        try {
            return $this->admin->postWithFile('/suppressions/import', [], 'csv', ['name' => 'x.csv', 'type' => 'text/csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($csv)]);
        } finally {
            unlink($tmp);
        }
    }

    private function flashAfter(\Kip\Http\Response $r): string
    {
        $this->assertSame(302, $r->status, $r->body);
        return $this->ok($this->admin->get('/suppressions'));
    }

    public function test_add_list_search_and_remove(): void
    {
        $body = $this->flashAfter($this->admin->postWithToken('/suppressions/add', ['email' => ' Ann@Dest.Test ', 'note' => 'asked to stop']));
        $this->assertSame(['ann@dest.test'], $this->emails());
        $this->assertStringContainsString('ann@dest.test will no longer receive mail', $body);
        $this->assertStringContainsString('asked to stop', $body);
        $this->assertStringContainsString('Manual', $body);
        $this->assertStringNotContainsString('will no longer receive mail', $this->ok($this->admin->get('/suppressions')), 'the notice shows once');

        (new Suppressions($this->db))->addPermanent('bob@dest.test', 'hard_bounce', 'log', '5.1.1', '550 no such user');
        $hit = $this->ok($this->admin->get('/suppressions', ['q' => 'bo']));
        $this->assertStringContainsString('bob@dest.test', $hit);
        $this->assertStringContainsString('5.1.1', $hit);
        $this->assertStringNotContainsString('>ann@dest.test<', $hit);
        $this->assertStringContainsString('No suppressed address starts with that', $this->ok($this->admin->get('/suppressions', ['q' => 'zzz'])));

        $this->flashAfter($this->admin->postWithToken('/suppressions/remove', ['email' => 'ann@dest.test']));
        $this->assertSame(['bob@dest.test'], $this->emails());
    }

    /** Removing lets mail go to someone who bounced or complained, so it takes a second click. */
    public function test_removing_takes_a_second_click_that_says_what_follows(): void
    {
        $this->admin->postWithToken('/suppressions/add', ['email' => 'ann@dest.test']);
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8">' . $this->ok($this->admin->get('/suppressions')));
        $x = new \DOMXPath($doc);
        // Next to the address, so the question is on screen on a phone without scrolling sideways.
        $details = $x->query("//tbody/tr/th/following-sibling::td[1]/details[.//form[@action='/suppressions/remove']]")->item(0);
        $this->assertNotNull($details, 'the remove button is one click from the page, or far from its address');
        $text = fn(string $path) => trim((string) $x->query($path, $details)->item(0)?->textContent);

        $this->assertFalse($details->hasAttribute('open'));
        $this->assertSame('Remove ann@dest.test', $text('summary'));
        $this->assertSame('Mail to this address will be sent again.', $text('p'));
        $this->assertSame('Yes, Remove ann@dest.test', $text('form/button'));
    }

    /** A long address has to wrap on a phone; it should part before the "@", not in the middle of a word. */
    public function test_a_long_address_in_the_table_can_wrap_before_the_at_sign(): void
    {
        (new Suppressions($this->db))->addPermanent('first.last@a-long-company-name.test', 'hard_bounce', 'log', '5.1.1', 'gone');
        $body = $this->ok($this->admin->get('/suppressions'));
        $this->assertStringContainsString('<th scope="row" class="ks-wrap ks-wrap--address">first.last<wbr>@a-long-company-name.test', $body);
    }

    public function test_a_bad_address_is_refused(): void
    {
        $body = $this->flashAfter($this->admin->postWithToken('/suppressions/add', ['email' => 'not an email']));
        $this->assertStringContainsString('not a valid email address', $body);
        $this->assertSame([], $this->emails());
    }

    public function test_manual_add_does_not_downgrade_a_complaint(): void
    {
        (new Suppressions($this->db))->addPermanent('c@dest.test', 'complaint', 'arf');
        $this->admin->postWithToken('/suppressions/add', ['email' => 'c@dest.test']);
        $this->assertSame('complaint', $this->db->one("SELECT reason FROM suppressions WHERE email = 'c@dest.test'")['reason']);
    }

    public function test_export_is_csv_and_defuses_formulas(): void
    {
        $s = new Suppressions($this->db);
        $s->addPermanent('ann@dest.test', 'hard_bounce', 'log', '5.1.1', '550 "gone", really');
        $s->addPermanent('eve@dest.test', 'manual', 'dashboard', null, '=HYPERLINK("x")');
        $r = $this->admin->get('/suppressions/export');
        $this->assertSame(200, $r->status);
        $this->assertStringStartsWith('text/csv', $r->headers['Content-Type']);
        $this->assertStringContainsString('attachment; filename="suppressions-', $r->headers['Content-Disposition']);
        $rows = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", $r->body)));
        $this->assertSame(['email', 'reason', 'source', 'dsn', 'detail', 'created_at', 'expires_at'], $rows[0]);
        $this->assertSame('ann@dest.test', $rows[1][0]);
        $this->assertSame('550 "gone", really', $rows[1][4]);
        $this->assertSame("'=HYPERLINK(\"x\")", $rows[2][4]);
    }

    public function test_import_reports_accepted_and_rejected(): void
    {
        $queries = [];
        $this->db->onQuery(function (string $q) use (&$queries): void { $queries[] = $q; });
        $body = $this->flashAfter($this->upload("a@dest.test\nB@Dest.test\nnot-an-email\n\nc@dest.test,bad reason\nd@dest.test\n"));
        $this->db->onQuery(static fn () => null);

        $this->assertSame(['a@dest.test', 'b@dest.test', 'd@dest.test'], $this->emails());
        $this->assertStringContainsString('Imported 3 addresses. Rejected 2.', $body);
        $this->assertStringContainsString('Line 3: not an email address', $body);
        $this->assertStringContainsString('Line 5: reason must be', $body);
        $this->assertCount(3, array_filter($queries, fn ($q) => str_starts_with(ltrim($q), 'INSERT INTO suppressions')), 'one write per good line, no more');
    }

    public function test_import_marks_the_postfix_map_dirty_once_not_per_row(): void
    {
        $queries = [];
        $this->db->onQuery(function (string $q) use (&$queries): void { $queries[] = $q; });
        $this->flashAfter($this->upload("a@dest.test\nb@dest.test\nc@dest.test\n"));
        $this->db->onQuery(static fn () => null);

        $this->assertCount(1, array_filter($queries, fn ($q) => preg_match('/^\\s*(INSERT|UPDATE|REPLACE)[^;]*settings/i', $q) === 1), 'one dirty-flag write for the whole import');
        $this->assertSame('1', $this->db->one("SELECT value FROM settings WHERE key = ?", [\App\Mail\SuppressMap::DIRTY_KEY])['value']);
    }

    public function test_the_export_round_trips_through_import(): void
    {
        $s = new Suppressions($this->db);
        $s->addPermanent('ann@dest.test', 'hard_bounce', 'log', '5.1.1', '550 gone');
        $s->addPermanent('bob@dest.test', 'complaint', 'arf');
        $csv = $this->admin->get('/suppressions/export')->body;
        $this->db->query('DELETE FROM suppressions');
        $body = $this->flashAfter($this->upload($csv));
        $this->assertStringContainsString('Imported 2 addresses. Rejected 0.', $body);
        $row = $this->db->one("SELECT reason, dsn, detail, source FROM suppressions WHERE email = 'ann@dest.test'");
        $this->assertSame(['hard_bounce', '5.1.1', '550 gone', 'import'], array_values($row));
    }

    public function test_an_address_the_export_had_to_quote_imports_as_itself(): void
    {
        $s = new Suppressions($this->db);
        foreach (['+tag@dest.test', '-dash@dest.test', '=eq@dest.test', "'=quoted@dest.test"] as $email) $s->addPermanent($email, 'complaint', 'arf', null, '-550 gone');
        $before = $this->emails();
        $csv = $this->admin->get('/suppressions/export')->body;
        $this->db->query('DELETE FROM suppressions');
        $this->flashAfter($this->upload($csv));
        $this->assertSame($before, $this->emails());
        $this->assertSame(['-550 gone'], array_values(array_unique(array_column($this->db->all('SELECT detail FROM suppressions'), 'detail'))));
    }

    public function test_a_file_saved_with_a_byte_order_mark_keeps_its_header(): void
    {
        $body = $this->flashAfter($this->upload("\xEF\xBB\xBFreason,email\ncomplaint,ann@dest.test\n"));
        $this->assertStringContainsString('Imported 1 address. Rejected 0.', $body);
        $this->assertSame('complaint', $this->db->one("SELECT reason FROM suppressions WHERE email = 'ann@dest.test'")['reason']);
        $this->flashAfter($this->upload("\xEF\xBB\xBFbob@dest.test\n"));
        $this->assertSame(['ann@dest.test', 'bob@dest.test'], $this->emails());
    }

    public function test_reimporting_the_export_keeps_temporary_blocks_temporary(): void
    {
        $s = new Suppressions($this->db);
        $s->addTemporary('soft@dest.test', 'soft_bounce', 'log');
        $s->add('old@dest.test', 'soft_bounce', 'log', null, null, '2000-01-01 00:00:00');
        $s->addPermanent('hard@dest.test', 'hard_bounce', 'log');
        $until = $this->db->one("SELECT expires_at FROM suppressions WHERE email = 'soft@dest.test'")['expires_at'];
        $csv = $this->admin->get('/suppressions/export')->body;
        $this->db->query('DELETE FROM suppressions');
        $body = $this->flashAfter($this->upload($csv));
        $this->assertStringContainsString('Imported 2 addresses. Rejected 0. Left out 1 that had already lapsed.', $body);
        $this->assertSame(['hard@dest.test', 'soft@dest.test'], $this->emails());
        $this->assertSame($until, $this->db->one("SELECT expires_at FROM suppressions WHERE email = 'soft@dest.test'")['expires_at']);
        $this->assertNull($this->db->one("SELECT expires_at FROM suppressions WHERE email = 'hard@dest.test'")['expires_at']);
    }

    public function test_an_unreadable_expiry_is_rejected_and_a_temporary_row_never_replaces_a_permanent_one(): void
    {
        (new Suppressions($this->db))->addPermanent('c@dest.test', 'complaint', 'arf');
        $body = $this->flashAfter($this->upload("email,reason,expires_at\nc@dest.test,soft_bounce,2999-01-01 00:00:00\nd@dest.test,soft_bounce,1/2/2999\n"));
        $this->assertStringContainsString('Line 3: expires_at must be', $body);
        $this->assertSame(['c@dest.test'], $this->emails());
        $this->assertSame(['complaint', null], array_values($this->db->one("SELECT reason, expires_at FROM suppressions WHERE email = 'c@dest.test'")));
    }

    public function test_import_without_a_file_or_with_an_oversized_one_is_refused(): void
    {
        $this->assertStringContainsString('Choose a CSV file', $this->flashAfter($this->admin->postWithToken('/suppressions/import')));
        $big = $this->upload(str_repeat("x@dest.test\n", 200000));
        $this->assertStringContainsString('too large', $this->flashAfter($big));
        $this->assertSame([], $this->emails());
    }
}
