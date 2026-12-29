<?php // tests/Mail/BounceDomainsEdgeCasesTest.php
namespace App\Tests\Mail;

use App\Mail\BounceDomains;
use App\Tests\Ops\OpsTestCase;

/** Which bounce hosts reach the Postfix routing list, and how a failed write is reported. */
final class BounceDomainsEdgeCasesTest extends OpsTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->spool . '/postfix';
    }

    private function add(string $bounce, ?string $name = null): void
    {
        static $n = 0;
        $n++;
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES (?,?,'active','2026-01-01 00:00:00')", [$name ?? "d$n.test", $bounce]);
    }

    private function lines(): array
    {
        $w = (new BounceDomains($this->db, $this->dir))->write();
        return array_values(array_filter(explode("\n", (string) file_get_contents($w['path']))));
    }

    private function quietly(callable $do): mixed
    {
        set_error_handler(fn() => true);
        try { return $do(); } finally { restore_error_handler(); }
    }

    /** @return array<string, array{string, bool}> */
    public static function hosts(): array
    {
        $label = fn(int $n) => str_repeat('a', $n);
        return [
            'two labels' => ['bounces.example.net', true],
            'digits and hyphens' => ['b-1.2-x.example.net', true],
            'upper case is folded' => ['Bounces.Example.NET', true],
            'padding is trimmed' => ["  bounces.example.net \n", true],
            'a single label' => ['localhost', false],
            'empty' => ['', false],
            'trailing dot' => ['bounces.example.net.', false],
            'leading dot' => ['.example.net', false],
            'empty label' => ['bounces..example.net', false],
            'leading hyphen' => ['-b.example.net', false],
            'trailing hyphen' => ['b-.example.net', false],
            'underscore' => ['b_b.example.net', false],
            'space inside' => ['b b.example.net', false],
            'non ascii' => ["b\u{e9}.example.net", false],
            'a label of 63' => [$label(63) . '.net', true],
            'a label of 64' => [$label(64) . '.net', false],
            'a name of 253' => [$label(63) . '.' . $label(63) . '.' . $label(63) . '.' . $label(61), true],
            'a name of 254' => [$label(63) . '.' . $label(63) . '.' . $label(63) . '.' . $label(62), false],
            'a newline inside' => ["a.example.net\nb.example.net", false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hosts')]
    public function test_only_well_formed_lowercase_hosts_reach_the_file(string $bounce, bool $kept): void
    {
        $this->db->query('DELETE FROM domains');
        $this->add($bounce);
        $w = (new BounceDomains($this->db, $this->dir))->write();
        $this->assertSame([$kept ? 1 : 0, $kept ? 0 : 1], [$w['count'], $w['skipped']]);
        if ($kept) $this->assertSame(strtolower(trim($bounce)) . "\n", file_get_contents($w['path']));
    }

    public function test_no_domains_writes_an_empty_file_and_says_nothing_changed_the_second_time(): void
    {
        $this->db->query('DELETE FROM domains');
        $b = new BounceDomains($this->db, $this->dir);
        $first = $b->write();
        $this->assertSame([0, true, ''], [$first['count'], $first['changed'], file_get_contents($first['path'])]);
        $this->assertFalse($b->write()['changed']);
    }

    public function test_removing_the_last_domain_empties_the_file_instead_of_leaving_stale_names(): void
    {
        $b = new BounceDomains($this->db, $this->dir);
        $b->write();
        $this->db->query('DELETE FROM domains');
        $w = $b->write();
        $this->assertTrue($w['changed']);
        $this->assertSame('', file_get_contents($w['path']));
    }

    public function test_two_domains_sharing_a_bounce_host_list_it_once_and_the_sort_is_bytewise(): void
    {
        $this->add('b.example.net');
        $this->add('B.example.net');
        $this->add('a-z.example.net');
        $this->add('a.example.net');
        $this->assertSame(['a-z.example.net', 'a.example.net', 'b.example.net', 'bounces.example.com'], $this->lines());
    }

    public function test_the_directory_is_created_with_its_parents_and_a_trailing_slash_is_harmless(): void
    {
        $b = new BounceDomains($this->db, $this->spool . '/x/y//');
        $path = $b->write()['path'];
        $this->assertSame($this->spool . '/x/y/kipsend-bounce-domains', $path);
        $this->assertFileExists($path);
    }

    public function test_a_directory_that_cannot_be_created_is_reported(): void
    {
        file_put_contents($this->spool . '/blocker', 'x');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot create the Postfix directory');
        $this->quietly(fn() => (new BounceDomains($this->db, $this->spool . '/blocker/postfix'))->write());
    }

    public function test_a_failed_move_into_place_throws_and_removes_its_temp_file(): void
    {
        mkdir($this->dir);
        mkdir($this->dir . '/kipsend-bounce-domains'); // the target name is taken by a directory
        try {
            $this->quietly(fn() => (new BounceDomains($this->db, $this->dir))->write());
            $this->fail('A failed write must be reported.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cannot write', $e->getMessage());
        }
        $this->assertSame(['kipsend-bounce-domains'], array_map('basename', glob($this->dir . '/*')));
    }

    public function test_the_file_is_readable_by_the_root_helper(): void
    {
        $w = (new BounceDomains($this->db, $this->dir))->write();
        $this->assertSame(0644, fileperms($w['path']) & 0777);
    }
}
