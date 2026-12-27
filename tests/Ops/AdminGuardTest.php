<?php // tests/Ops/AdminGuardTest.php
namespace App\Tests\Ops;
use App\Ops\AdminGuard;
use Kip\Http\{Request, Response};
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

    public function test_a_delete_the_database_refused_is_explained_instead_of_a_server_error(): void
    {
        $delete = new Request('POST', '/admin/delete/domains/1', [], [], []);
        $r = AdminGuard::explain($delete, new Response('Server Error', 500));
        $this->assertSame(409, $r->status);
        $this->assertStringContainsString('other records still point to it', $r->body);
    }

    public function test_other_responses_are_left_alone(): void
    {
        foreach ([['POST', '/admin/delete/domains/1', 302], ['POST', '/admin/delete/domains/1', 403], ['POST', '/admin/update/users/1', 500], ['POST', '/v1/send', 500]] as [$method, $path, $status]) {
            $sent = new Response('as it was', $status);
            $this->assertSame($sent, AdminGuard::explain(new Request($method, $path, [], [], []), $sent), "$method $path $status");
        }
    }

    public function test_the_row_editor_holds_a_typed_password_to_the_same_length_as_the_reset_page(): void
    {
        foreach (['/admin/store/users', '/admin/update/users/3'] as $path) {
            $r = AdminGuard::refuse(new Request('POST', $path, [], ['password_hash' => str_repeat('a', 14)], []));
            $this->assertSame(422, $r?->status, $path);
            $this->assertStringContainsString('at least 15 characters', $r->body);
            // Fifteen is enough, and a blank field keeps the password the account already has.
            foreach (['fifteen letters', ''] as $password) {
                $this->assertNull(AdminGuard::refuse(new Request('POST', $path, [], ['password_hash' => $password], [])), $path);
            }
        }
    }

    public function test_the_row_editor_refuses_a_password_that_is_easy_to_guess(): void
    {
        foreach (['/admin/store/users', '/admin/update/users/3'] as $path) {
            foreach ([str_repeat('a', 15), 'robinrobinrobin1'] as $password) {
                $r = AdminGuard::refuse(new Request('POST', $path, [], ['email' => 'robin@example.test', 'password_hash' => $password], []));
                $this->assertSame(422, $r?->status, "$path $password");
                $this->assertStringContainsString('too easy to guess', $r->body);
            }
        }
    }

    public function test_the_row_editor_refuses_a_password_that_hashing_would_throw_on(): void
    {
        foreach (['/admin/store/users', '/admin/update/users/3'] as $path) {
            // In the middle: the field is trimmed, and trimming takes a NUL byte off either end.
            $r = AdminGuard::refuse(new Request('POST', $path, [], ['password_hash' => "four unrelated\0words here"], []));
            $this->assertSame(422, $r?->status, $path);
            $this->assertStringContainsString('NUL byte', $r->body);
        }
    }

    public function test_no_row_view_shows_a_webhook_signing_secret(): void
    {
        foreach (['/admin/browse/webhooks', '/admin/data/webhooks', '/admin/confirmdelete/webhooks/1'] as $path) {
            $r = AdminGuard::refuse(new Request('GET', $path, [], [], []));
            $this->assertSame(403, $r?->status, $path);
            $this->assertStringContainsString('signing secrets', $r->body);
        }
    }

    public function test_a_list_where_the_row_editor_expects_one_value_is_refused(): void
    {
        foreach ([['GET', '/admin/browse/users', ['page' => ['1']], []], ['GET', '/admin/data/users', ['col' => ['email']], []],
                  ['GET', '/admin/logs', ['path' => ['/']], []], ['POST', '/admin/update/users/1', [], ['email' => ['a@b.test']]]] as [$method, $path, $get, $post]) {
            $r = AdminGuard::refuse(new Request($method, $path, $get, $post, []));
            $this->assertSame(400, $r?->status, $method . ' ' . $path);
        }
    }

    public function test_lists_outside_the_row_editor_are_left_alone(): void
    {
        $this->assertNull(AdminGuard::refuse(new Request('POST', '/webhooks/create', [], ['events' => ['delivered']], [])));
        $this->assertNull(AdminGuard::refuse(new Request('GET', '/administrator', ['q' => ['x']], [], [])));
    }

    public function test_other_tables_and_other_admin_pages_pass(): void
    {
        foreach (['/admin/edit/users/1', '/admin/browse/domains', '/admin/schema/webhooks', '/admin/delete/suppressions/2', '/admin/store/api_keys', '/dashboard'] as $p) {
            $this->assertNull(AdminGuard::refuse(new Request('GET', $p, [], [], [])), $p);
        }
    }
}
