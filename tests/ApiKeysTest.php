<?php // tests/ApiKeysTest.php
namespace App\Tests;
use App\Mail\ApiKeys;
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

final class ApiKeysTest extends TestCase
{
    private Database $db;
    private ApiKeys $keys;

    protected function setUp(): void
    {
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__) . '/app/views']);
        $this->db = $app->container->make(Database::class);
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.php') as $f) {
            (require $f)->up($this->db);
        }
        $this->keys = new ApiKeys($this->db);
    }

    private function lastUsed(): ?string
    {
        return $this->db->one('SELECT last_used_at FROM api_keys')['last_used_at'];
    }

    public function test_the_first_use_stamps_last_used(): void
    {
        $plain = $this->keys->create('k');
        $this->assertNull($this->lastUsed());
        $this->assertNotNull($this->keys->authenticate("Bearer $plain"));
        $this->assertNotNull($this->lastUsed());
    }

    public function test_a_recent_stamp_is_not_rewritten_but_a_stale_one_is(): void
    {
        $plain = $this->keys->create('k');
        $recent = gmdate('Y-m-d H:i:s', time() - 10);
        $this->db->query('UPDATE api_keys SET last_used_at = ?', [$recent]);
        $this->assertNotNull($this->keys->authenticate("Bearer $plain"));
        $this->assertSame($recent, $this->lastUsed(), 'used 10 seconds ago: no write');

        $this->db->query('UPDATE api_keys SET last_used_at = ?', [gmdate('Y-m-d H:i:s', time() - 120)]);
        $this->keys->authenticate("Bearer $plain");
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s', time() - 5), $this->lastUsed(), 'used two minutes ago: refreshed');
    }

    public function test_a_wrong_or_revoked_key_authenticates_nothing(): void
    {
        $plain = $this->keys->create('k');
        $this->assertNull($this->keys->authenticate('Bearer ks_' . str_repeat('0', 40)));
        $this->db->query('UPDATE api_keys SET revoked_at = ?', [gmdate('Y-m-d H:i:s')]);
        $this->assertNull($this->keys->authenticate("Bearer $plain"));
        $this->assertNull($this->lastUsed());
    }
}
