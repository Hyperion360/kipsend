<?php // tests/Mail/SuppressMapEdgeCasesTest.php
namespace App\Tests\Mail;

use App\Mail\{SuppressMap, Suppressions};
use App\Tests\Ops\OpsTestCase;

/** What may reach a Postfix lookup file, when the file is rewritten, and what a failed write leaves behind. */
final class SuppressMapEdgeCasesTest extends OpsTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->spool . '/postfix';
    }

    private function map(?string $dir = null): SuppressMap { return new SuppressMap($this->db, $dir ?? $this->dir); }

    private function add(string $email, ?string $expires = null): void
    {
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at, expires_at) VALUES (?, 'hard_bounce', 't', ?, ?)", [$email, $this->stamp(), $expires]);
    }

    /** Runs $do with PHP warnings swallowed, for code that reports a failed rename as a warning plus an exception. */
    private function quietly(callable $do): mixed
    {
        set_error_handler(fn() => true);
        try { return $do(); } finally { restore_error_handler(); }
    }

    /** @return array<string, array{string, ?string}> */
    public static function addresses(): array
    {
        $long = fn(int $n) => str_repeat('a', $n - 7) . '@x.test';
        return [
            'plain' => ['user@x.test', 'user@x.test'],
            'upper case is folded' => ['User@X.Test', 'user@x.test'],
            'plus tag' => ['a+b@x.test', 'a+b@x.test'],
            'percent and bang are allowed' => ['a%b!c@x.test', 'a%b!c@x.test'],
            'hash inside is fine' => ['a#b@x.test', 'a#b@x.test'],
            'no domain dots needed' => ['a@localhost', 'a@localhost'],
            'empty' => ['', null],
            'leading hash is a comment' => ['#a@x.test', null],
            'a space would end the key' => ['a b@x.test', null],
            'a leading space would continue the line' => [' a@x.test', null],
            'tab' => ["a\t@x.test", null],
            'carriage return' => ["a\r@x.test", null],
            'newline' => ["a\n@x.test", null],
            'nul byte' => ["a\0@x.test", null],
            'delete character' => ["a\x7f@x.test", null],
            'non ascii' => ["\u{e9}@x.test", null],
            'double quote' => ['a"b@x.test', null],
            'backslash' => ['a\\b@x.test', null],
            'two at signs' => ['a@b@x.test', null],
            'no at sign' => ['ax.test', null],
            'starts with at' => ['@x.test', null],
            'ends with at' => ['a@', null],
            '254 characters' => [$long(254), $long(254)],
            '255 characters' => [$long(255), null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('addresses')]
    public function test_escape_gives_a_safe_key_or_nothing(string $in, ?string $out): void
    {
        $this->assertSame($out, SuppressMap::escape($in));
    }

    public function test_an_empty_list_still_writes_a_header_and_no_data_lines(): void
    {
        $w = $this->map()->write($this->stamp());
        $this->assertSame(['count' => 0, 'skipped' => 0, 'changed' => true], ['count' => $w['count'], 'skipped' => $w['skipped'], 'changed' => $w['changed']]);
        $text = (string) file_get_contents($w['path']);
        $this->assertStringContainsString('Suppressed recipients (0)', $text);
        $this->assertSame([], array_filter(explode("\n", $text), fn($l) => $l !== '' && $l[0] !== '#'));
    }

    public function test_the_header_count_and_path_match_the_data(): void
    {
        $this->add('a@x.test');
        $this->add('b@x.test');
        $this->add('bad address@x.test');
        $w = $this->map()->write($this->stamp());
        $text = (string) file_get_contents($w['path']);
        $this->assertStringContainsString('Suppressed recipients (2)', $text);
        $this->assertStringContainsString('postmap hash:' . $w['path'], $text);
        $this->assertSame(1, $w['skipped']);
    }

    public function test_an_address_expiring_exactly_now_is_left_out_and_one_second_later_it_is_in(): void
    {
        $this->add('edge@x.test', $this->stamp());
        $this->add('later@x.test', $this->stamp(1));
        $this->add('never@x.test', null);
        $text = (string) file_get_contents($this->map()->write($this->stamp())['path']);
        $this->assertStringNotContainsString('edge@x.test', $text);
        $this->assertStringContainsString('later@x.test', $text);
        $this->assertStringContainsString('never@x.test', $text);
    }

    public function test_an_address_that_lapses_changes_the_file_on_the_next_write(): void
    {
        $this->add('soon@x.test', $this->stamp(60));
        $m = $this->map();
        $this->assertTrue($m->write($this->stamp())['changed']);
        $this->assertFalse($m->write($this->stamp(30))['changed']);
        $after = $m->write($this->stamp(61));
        $this->assertTrue($after['changed']);
        $this->assertStringNotContainsString('soon@x.test', (string) file_get_contents($after['path']));
    }

    public function test_a_list_of_only_unsafe_addresses_counts_zero_and_skips_all(): void
    {
        foreach (['#a@x.test', 'b c@x.test', 'noat'] as $e) $this->add($e);
        $w = $this->map()->write($this->stamp());
        $this->assertSame([0, 3], [$w['count'], $w['skipped']]);
    }

    public function test_a_hand_edited_file_is_put_back_on_the_next_write(): void
    {
        $this->add('a@x.test');
        $m = $this->map();
        $path = $m->write($this->stamp())['path'];
        file_put_contents($path, "# tampered\n", FILE_APPEND);
        $w = $m->write($this->stamp());
        $this->assertTrue($w['changed']);
        $this->assertStringNotContainsString('tampered', (string) file_get_contents($path));
    }

    public function test_the_directory_is_created_when_missing_and_the_file_is_world_readable(): void
    {
        $deep = $this->spool . '/a/b/c';
        $w = $this->map($deep)->write($this->stamp());
        $this->assertFileExists($deep . '/kipsend-suppressed');
        $this->assertSame(0644, fileperms($w['path']) & 0777);
    }

    public function test_a_trailing_slash_on_the_directory_does_not_double_up(): void
    {
        $this->assertSame($this->dir . '/kipsend-suppressed', $this->map($this->dir . '///')->path());
    }

    public function test_a_directory_that_cannot_be_created_is_an_error_not_a_silent_skip(): void
    {
        file_put_contents($this->spool . '/blocker', 'a file where a directory should be');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot create the Postfix directory');
        $this->quietly(fn() => $this->map($this->spool . '/blocker/postfix')->write($this->stamp()));
    }

    public function test_a_failed_move_into_place_throws_and_leaves_no_temp_files(): void
    {
        $this->add('a@x.test');
        mkdir($this->dir);
        mkdir($this->dir . '/kipsend-suppressed'); // the target name is taken by a directory
        try {
            $this->quietly(fn() => $this->map()->write($this->stamp()));
            $this->fail('The failed move must be reported.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cannot write', $e->getMessage());
        }
        $this->assertSame(['kipsend-suppressed'], array_map('basename', glob($this->dir . '/*')));
    }

    public function test_writes_through_the_suppressions_api_land_in_the_file_lowercased(): void
    {
        $sup = new Suppressions($this->db);
        $sup->addPermanent('Mixed.Case@X.Test', 'hard_bounce', 'test');
        $sup->add('MANUAL@x.test', 'manual', 'test');
        $text = (string) file_get_contents($this->map()->write($this->stamp())['path']);
        $this->assertStringContainsString("manual@x.test REJECT 5.7.1 Recipient suppressed by policy\n", $text);
        $this->assertStringContainsString('mixed.case@x.test REJECT', $text);
        $this->assertStringNotContainsString('MANUAL', $text);
    }
}
