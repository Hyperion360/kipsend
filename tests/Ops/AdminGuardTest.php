<?php // tests/Ops/AdminGuardTest.php
namespace App\Tests\Ops;
use App\Ops\AdminGuard;
use Kip\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminGuardTest extends TestCase
{
    /** @return list<array{string,string}> */
    public static function closed(): array
    {
        $out = [];
        foreach (['domains', 'dkim_keys', 'webhooks'] as $t) {
            foreach (['create', 'store', 'edit', 'update'] as $a) $out[] = ["/admin/$a/$t", $a === 'store' || $a === 'update' ? 'POST' : 'GET'];
            $out[] = ["/admin/edit/$t/3", 'GET'];
            $out[] = ["/admin/update/$t/3", 'POST'];
        }
        return $out;
    }

    #[DataProvider('closed')]
    public function test_the_row_editor_is_refused_for_the_sensitive_tables(string $path, string $method): void
    {
        $r = AdminGuard::refuse(new Request($method, $path, [], [], []));
        $this->assertSame(403, $r?->status);
    }

    public function test_other_tables_and_other_admin_pages_pass(): void
    {
        foreach (['/admin/edit/users/1', '/admin/browse/domains', '/admin/schema/webhooks', '/admin/delete/suppressions/2', '/admin/store/api_keys', '/dashboard'] as $p) {
            $this->assertNull(AdminGuard::refuse(new Request('GET', $p, [], [], [])), $p);
        }
    }
}
