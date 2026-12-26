<?php // tests/Ops/AdminBrowseTest.php
namespace App\Tests\Ops;
use Kip\{App, Database};
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

/** The /admin table browser selects rows by rowid, so a table without one answers 500. */
final class AdminBrowseTest extends TestCase
{
    public function test_every_table_can_be_browsed(): void
    {
        $root = dirname(__DIR__, 2);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => "$root/app",
            'controller_namespace' => 'App\\Controllers\\', 'views' => "$root/app/views", 'admin' => ['enabled' => true]]);
        $db = $app->container->make(Database::class);
        foreach (glob("$root/app/migrations/*.php") as $f) (require $f)->up($db);
        $db->query("INSERT INTO users (email, password_hash, is_admin) VALUES ('boss@example.com', 'x', 1)");
        $admin = (new TestClient($app))->actingAs(1);

        $tables = array_column($db->all("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%' ORDER BY name"), 'name');
        $this->assertContains('unsubscribe_links', $tables);
        foreach ($tables as $table) $this->assertSame(200, $admin->get("/admin/browse/$table")->status, $table);
    }
}
