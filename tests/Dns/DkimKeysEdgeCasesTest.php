<?php // tests/Dns/DkimKeysEdgeCasesTest.php
namespace App\Tests\Dns;

use App\Dns\DkimKeys;
use Kip\{App, Database};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Selector rules, what a failed key write leaves behind, activation order, and the signer config files. */
final class DkimKeysEdgeCasesTest extends TestCase
{
    private Database $db;
    private string $dir;
    private int $domainId;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app']);
        $this->db = $app->container->make(Database::class);
        foreach (['011_create_domains', '040_create_dkim_keys', '041_create_dns_checks', '056_create_settings'] as $m) {
            (require "$root/app/migrations/$m.php")->up($this->db);
        }
        $this->db->query("INSERT INTO domains (name, bounce_domain, created_at) VALUES ('example.test','bounces.example.test','2026-01-01 00:00:00')");
        $this->domainId = (int) $this->db->lastInsertId();
        $this->dir = sys_get_temp_dir() . '/kipsend-dkim-edge-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) if (is_file($f) || is_link($f)) @unlink($f);
        @rmdir($this->dir);
    }

    private function keys(?string $dir = null): DkimKeys { return new DkimKeys($this->db, $dir ?? $this->dir); }

    private function quietly(callable $do): mixed
    {
        set_error_handler(fn() => true);
        try { return $do(); } finally { restore_error_handler(); }
    }

    private function keyStatus(string $selector): string
    {
        return $this->db->one('SELECT status FROM dkim_keys WHERE selector = ?', [$selector])['status'];
    }

    public function test_the_default_selector_is_ks_plus_the_utc_year_and_month(): void
    {
        $this->assertSame('ks202601', DkimKeys::defaultSelector(gmmktime(0, 0, 0, 1, 1, 2026)));
        $this->assertSame('ks202512', DkimKeys::defaultSelector(gmmktime(23, 59, 59, 12, 31, 2025)), 'the last second of the month stays in it');
        $this->assertSame('ks202602', DkimKeys::defaultSelector(gmmktime(0, 0, 0, 2, 1, 2026)));
        $this->assertSame('ks' . gmdate('Ym'), DkimKeys::defaultSelector());
    }

    public function test_txt_value_and_chunks_split_on_255_and_rejoin(): void
    {
        $this->assertSame('v=DKIM1; k=rsa; p=ABC', DkimKeys::txtValue('ABC'));
        $this->assertSame([''], DkimKeys::chunks('') === [] ? [''] : DkimKeys::chunks(''));
        $this->assertSame([str_repeat('a', 255)], DkimKeys::chunks(str_repeat('a', 255)));
        $this->assertSame([255, 1], array_map('strlen', DkimKeys::chunks(str_repeat('a', 256))));
        $this->assertSame([255, 255, 90], array_map('strlen', DkimKeys::chunks(str_repeat('a', 600))));
    }

    /** @return array<string, array{string, bool}> */
    public static function selectors(): array
    {
        return [
            'letters and digits' => ['ks202601', true],
            'a single letter' => ['a', true],
            'a single digit' => ['7', true],
            'hyphen inside' => ['my-key-1', true],
            'upper case is folded' => ['KS202601', true],
            'leading hyphen' => ['-a', false],
            'trailing hyphen' => ['a-', false],
            'a lone hyphen' => ['-', false],
            'empty' => ['', false],
            'dot' => ['a.b', false],
            'underscore' => ['a_b', false],
            'space' => ['a b', false],
            'slash would climb out of the key folder' => ['../x', false],
            'non ascii' => ["k\u{e9}", false],
        ];
    }

    #[DataProvider('selectors')]
    public function test_selector_rules(string $selector, bool $valid): void
    {
        if (!$valid) $this->expectException(\InvalidArgumentException::class);
        $k = $this->keys()->generate($this->domainId, 'example.test', $selector);
        $this->assertSame(strtolower($selector), $k['selector']);
        $this->assertSame(strtolower($selector) . '._domainkey.example.test', $k['host']);
        $this->assertStringEndsWith('/example.test.' . strtolower($selector) . '.private', $k['path']);
    }

    public function test_a_rejected_selector_leaves_no_row_and_no_directory(): void
    {
        try { $this->keys()->generate($this->domainId, 'example.test', '-bad'); } catch (\InvalidArgumentException) {}
        $this->assertSame([], $this->keys()->forDomain($this->domainId));
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function test_selector_case_does_not_make_a_second_key_and_other_domains_may_reuse_a_selector(): void
    {
        $this->keys()->generate($this->domainId, 'example.test', 'Ks1');
        try {
            $this->keys()->generate($this->domainId, 'example.test', 'kS1');
            $this->fail('The same selector in another case is the same selector.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already exists for example.test', $e->getMessage());
        }
        $this->db->query("INSERT INTO domains (name, bounce_domain, created_at) VALUES ('other.test','b.other.test','2026-01-01 00:00:00')");
        $other = (int) $this->db->lastInsertId();
        $this->keys()->generate($other, 'other.test', 'ks1');
        $this->assertCount(2, glob($this->dir . '/*.private'));
    }

    public function test_the_key_folder_is_created_with_parents_and_an_existing_one_is_left_alone(): void
    {
        $deep = $this->dir . '/a/b';
        $this->keys($deep)->generate($this->domainId, 'example.test', 'ks1');
        $this->assertFileExists($deep . '/example.test.ks1.private');
        $this->keys($deep . '/')->generate($this->domainId, 'example.test', 'ks2');
        $this->assertFileExists($deep . '/example.test.ks2.private', 'a trailing slash does not double up');
        foreach (glob($deep . '/*') as $f) unlink($f);
        rmdir($deep);
        rmdir($this->dir . '/a');
    }

    public function test_a_key_folder_that_cannot_be_made_is_an_error_before_any_row_is_written(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir . '/blocker', 'a file');
        try {
            $this->quietly(fn() => $this->keys($this->dir . '/blocker/keys')->generate($this->domainId, 'example.test', 'ks1'));
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cannot create the DKIM directory', $e->getMessage());
        }
        $this->assertSame([], $this->keys()->forDomain($this->domainId));
    }

    public function test_a_directory_in_the_way_of_the_key_file_also_removes_the_row(): void
    {
        mkdir($this->dir . '/example.test.ks1.private', 0700, true);
        try {
            $this->quietly(fn() => $this->keys()->generate($this->domainId, 'example.test', 'ks1'));
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }
        $this->assertSame([], $this->keys()->forDomain($this->domainId));
        $this->assertDirectoryExists($this->dir . '/example.test.ks1.private', 'what was there is left alone');
        rmdir($this->dir . '/example.test.ks1.private');
    }

    public function test_after_a_failed_generate_the_same_selector_can_be_tried_again(): void
    {
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir . '/example.test.ks1.private', 'stale');
        try { $this->keys()->generate($this->domainId, 'example.test', 'ks1'); } catch (\RuntimeException) {}
        unlink($this->dir . '/example.test.ks1.private');
        $k = $this->keys()->generate($this->domainId, 'example.test', 'ks1');
        $this->assertStringContainsString('BEGIN', file_get_contents($k['path']));
        $this->assertCount(1, $this->keys()->forDomain($this->domainId));
    }

    public function test_stored_public_key_has_no_pem_armour_or_whitespace(): void
    {
        $k = $this->keys()->generate($this->domainId, 'example.test', 'ks1');
        $pub = $this->keys()->forDomain($this->domainId)[0]['public_key'];
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9+\/=]+$/', $pub);
        $this->assertSame('v=DKIM1; k=rsa; p=' . $pub, $k['txt']);
        $this->assertSame('pending', $this->keyStatus('ks1'));
        $this->assertNull($this->db->one('SELECT activated_at FROM dkim_keys')['activated_at']);
    }

    public function test_activation_rules(): void
    {
        $keys = $this->keys();
        $keys->generate($this->domainId, 'example.test', 'ks1');
        $keys->generate($this->domainId, 'example.test', 'ks2');

        $keys->activate($this->domainId, 'KS1');
        $this->assertSame(['active', 'pending'], [$this->keyStatus('ks1'), $this->keyStatus('ks2')], 'the selector is matched case-insensitively');
        $stamp = $this->db->one("SELECT activated_at FROM dkim_keys WHERE selector = 'ks1'")['activated_at'];
        $this->assertNotNull($stamp);

        $keys->activate($this->domainId, 'ks1');
        $this->assertSame($stamp, $this->db->one("SELECT activated_at FROM dkim_keys WHERE selector = 'ks1'")['activated_at'], 'activating the active key again changes nothing');
        $this->assertSame('active', $this->keyStatus('ks1'));

        $keys->activate($this->domainId, 'ks2');
        $this->assertSame(['retired', 'active'], [$this->keyStatus('ks1'), $this->keyStatus('ks2')]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('retired and cannot be activated again');
        $keys->activate($this->domainId, 'ks1');
    }

    public function test_activation_is_scoped_to_one_domain(): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, created_at) VALUES ('other.test','b.other.test','2026-01-01 00:00:00')");
        $other = (int) $this->db->lastInsertId();
        $keys = $this->keys();
        $keys->generate($this->domainId, 'example.test', 'ks1');
        $keys->generate($other, 'other.test', 'ks1');
        $keys->activate($this->domainId, 'ks1');
        $keys->activate($other, 'ks1');
        $keys->generate($other, 'other.test', 'ks2');
        $keys->activate($other, 'ks2');
        $rows = $this->db->all('SELECT domain_id, selector, status FROM dkim_keys ORDER BY id');
        $this->assertSame(['active', 'retired', 'active'], array_column($rows, 'status'), 'rotating the other domain never retires ours');
    }

    public function test_activating_for_the_wrong_domain_is_an_unknown_key(): void
    {
        $this->keys()->generate($this->domainId, 'example.test', 'ks1');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No key with selector ks1');
        $this->keys()->activate($this->domainId + 1, 'ks1');
    }

    public function test_write_config_with_no_active_key_writes_two_empty_files(): void
    {
        $this->keys()->generate($this->domainId, 'example.test', 'ks1'); // pending only
        $paths = $this->keys()->writeConfig();
        $this->assertSame(['', ''], [file_get_contents($paths['key_table']), file_get_contents($paths['signing_table'])]);
    }

    public function test_write_config_lists_every_domain_sorted_by_name_and_replaces_old_content(): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, created_at) VALUES ('alpha.test','b.alpha.test','2026-01-01 00:00:00')");
        $alpha = (int) $this->db->lastInsertId();
        $keys = $this->keys();
        $a = $keys->generate($this->domainId, 'example.test', 'ks1');
        $b = $keys->generate($alpha, 'alpha.test', 'ks9');
        $keys->activate($this->domainId, 'ks1');
        $keys->activate($alpha, 'ks9');
        $paths = $keys->writeConfig();
        $this->assertSame(
            "ks9._domainkey.alpha.test alpha.test:ks9:{$b['path']}\nks1._domainkey.example.test example.test:ks1:{$a['path']}\n",
            file_get_contents($paths['key_table'])
        );
        $this->assertSame("*@alpha.test ks9._domainkey.alpha.test\n*@example.test ks1._domainkey.example.test\n", file_get_contents($paths['signing_table']));

        $this->db->query("UPDATE dkim_keys SET status = 'retired'");
        $keys->writeConfig();
        $this->assertSame('', file_get_contents($paths['key_table']), 'a stale line never survives a rewrite');
        $this->assertSame([], glob($this->dir . '/*.tmp*'));
    }

    public function test_write_config_creates_a_missing_folder_and_reports_one_it_cannot_make(): void
    {
        $this->keys($this->dir . '/new')->writeConfig();
        $this->assertFileExists($this->dir . '/new/KeyTable');
        unlink($this->dir . '/new/KeyTable');
        unlink($this->dir . '/new/SigningTable');
        unlink($this->dir . '/new/apply-requested');
        rmdir($this->dir . '/new');

        file_put_contents($this->dir . '/blocker', 'a file');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot create the DKIM directory');
        $this->quietly(fn() => $this->keys($this->dir . '/blocker/keys')->writeConfig());
    }

    public function test_write_config_fails_loudly_when_a_table_cannot_be_replaced_and_leaves_no_temp_file(): void
    {
        mkdir($this->dir . '/KeyTable', 0700, true); // a directory sits where the table goes
        try {
            $this->quietly(fn() => $this->keys()->writeConfig());
            $this->fail('expected a failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cannot write', $e->getMessage());
        }
        $this->assertSame([], glob($this->dir . '/*.tmp*'));
        rmdir($this->dir . '/KeyTable');
    }
}
