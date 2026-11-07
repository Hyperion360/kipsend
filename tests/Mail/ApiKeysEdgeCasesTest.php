<?php // tests/Mail/ApiKeysEdgeCasesTest.php
namespace App\Tests\Mail;

use App\Mail\ApiKeys;
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

/** Naming rules, header parsing and revocation of API keys, on a real database with every migration. */
final class ApiKeysEdgeCasesTest extends TestCase
{
    private Database $db;
    private ApiKeys $keys;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => $root . '/app/views']);
        $this->db = $app->container->make(Database::class);
        foreach (glob($root . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->keys = new ApiKeys($this->db);
    }

    public function test_a_new_key_is_ks_plus_40_hex_and_only_its_hash_and_prefix_are_stored(): void
    {
        $plain = $this->keys->create('site');
        $this->assertMatchesRegularExpression('/^ks_[0-9a-f]{40}$/D', $plain);
        $row = $this->db->one('SELECT * FROM api_keys');
        $this->assertSame(substr($plain, 0, 9), $row['key_prefix']);
        $this->assertSame(hash('sha256', $plain), $row['key_hash']);
        foreach ($row as $value) $this->assertStringNotContainsString($plain, (string) $value);
        $this->assertNotSame($plain, $this->keys->create('other'), 'two keys are never the same');
    }

    public function test_the_name_is_trimmed_and_a_blank_name_is_refused(): void
    {
        $this->keys->create("  Billing \t");
        $this->assertSame('Billing', $this->db->one('SELECT name FROM api_keys')['name']);
        foreach (['', '   ', "\n\t"] as $blank) {
            try {
                $this->keys->create($blank);
                $this->fail('A blank name must be refused.');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Give the key a name.', $e->getMessage());
            }
        }
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM api_keys')['n']);
    }

    public function test_a_live_name_clashes_whatever_its_case_or_padding(): void
    {
        $this->keys->create('Site');
        foreach (['site', 'SITE', '  sItE  '] as $again) {
            try {
                $this->keys->create($again);
                $this->fail("'$again' must clash with 'Site'.");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('already exists', $e->getMessage());
            }
        }
    }

    public function test_a_revoked_keys_name_can_be_reused_and_the_old_key_stays_dead(): void
    {
        $old = $this->keys->create('Site');
        $this->keys->revoke((int) $this->db->one('SELECT id FROM api_keys')['id']);
        $new = $this->keys->create('site');
        $this->assertNull($this->keys->authenticate("Bearer $old"));
        $this->assertNotNull($this->keys->authenticate("Bearer $new"));
    }

    public function test_a_create_that_loses_a_race_to_the_unique_index_gets_the_friendly_message(): void
    {
        // Stand in for a second request that slipped between the name check and the insert.
        $this->db->query("CREATE TRIGGER lose_the_race BEFORE INSERT ON api_keys BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: api_keys.name'); END");
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("A key named 'Racer' already exists");
        $this->keys->create('Racer');
    }

    public function test_any_other_database_error_during_create_is_not_disguised(): void
    {
        $this->db->query("CREATE TRIGGER disk_trouble BEFORE INSERT ON api_keys BEGIN SELECT RAISE(ABORT, 'disk I/O error'); END");
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('disk I/O error');
        $this->keys->create('Racer');
    }

    public function test_limits_and_policy_are_stored_as_given(): void
    {
        $this->keys->create('scoped', null, 7, 'block', 55);
        $row = $this->db->one('SELECT daily_limit, spam_policy, spam_min_score, domain_id FROM api_keys');
        $this->assertSame([7, 'block', 55, null], [(int) $row['daily_limit'], $row['spam_policy'], (int) $row['spam_min_score'], $row['domain_id']]);
    }

    /** @return array<string, array{?string}> */
    public static function unusableHeaders(): array
    {
        $k = 'ks_' . str_repeat('a', 40);
        return [
            'none' => [null],
            'empty' => [''],
            'scheme only' => ['Bearer'],
            'scheme and spaces' => ['Bearer   '],
            'wrong scheme' => ["Basic $k"],
            'no scheme' => [$k],
            'token too short' => ['Bearer ks_' . str_repeat('a', 39)],
            'token too long' => ['Bearer ks_' . str_repeat('a', 41)],
            'non-hex character' => ['Bearer ks_' . str_repeat('a', 39) . 'g'],
            'wrong prefix' => ['Bearer kx_' . str_repeat('a', 40)],
            'a second token' => ["Bearer $k $k"],
            'trailing junk' => ["Bearer $k;"],
            'newline in the middle' => ["Bearer\n$k\nX"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableHeaders')]
    public function test_malformed_authorization_headers_find_nothing(?string $header): void
    {
        $this->assertNull($this->keys->authenticate($header));
    }

    public function test_the_scheme_is_case_insensitive_and_surrounding_whitespace_is_ignored(): void
    {
        $plain = $this->keys->create('k');
        foreach (["bearer $plain", "BEARER   $plain", "  Bearer $plain  ", "Bearer\t$plain"] as $header) {
            $this->assertNotNull($this->keys->authenticate($header), json_encode($header));
        }
    }

    public function test_the_key_itself_is_case_sensitive_because_the_hash_is(): void
    {
        $plain = $this->keys->create('k');
        $this->assertNull($this->keys->authenticate('Bearer ' . strtoupper($plain)));
    }

    public function test_the_last_used_stamp_is_refreshed_only_after_a_minute(): void
    {
        $plain = $this->keys->create('k');
        $stamp = fn(int $ago) => gmdate('Y-m-d H:i:s', time() - $ago);
        $this->db->query('UPDATE api_keys SET last_used_at = ?', [$stamp(50)]);
        $before = $this->db->one('SELECT last_used_at FROM api_keys')['last_used_at'];
        $this->keys->authenticate("Bearer $plain");
        $this->assertSame($before, $this->db->one('SELECT last_used_at FROM api_keys')['last_used_at'], '50 seconds old is fresh enough');

        $this->db->query('UPDATE api_keys SET last_used_at = ?', [$stamp(70)]);
        $before = $this->db->one('SELECT last_used_at FROM api_keys')['last_used_at'];
        $this->keys->authenticate("Bearer $plain");
        $this->assertGreaterThan($before, $this->db->one('SELECT last_used_at FROM api_keys')['last_used_at']);
    }

    public function test_revoking_twice_keeps_the_first_time_and_an_unknown_id_is_harmless(): void
    {
        $this->keys->create('k');
        $id = (int) $this->db->one('SELECT id FROM api_keys')['id'];
        $this->db->query('UPDATE api_keys SET revoked_at = ?', ['2026-01-02 03:04:05']);
        $this->keys->revoke($id);
        $this->keys->revoke(9999);
        $this->assertSame('2026-01-02 03:04:05', $this->db->one('SELECT revoked_at FROM api_keys')['revoked_at']);
    }

    public function test_the_returned_row_carries_the_scope_and_pause_state_the_send_path_needs(): void
    {
        $plain = $this->keys->create('k', null, 9);
        $row = $this->keys->authenticate("Bearer $plain");
        $this->assertSame(9, (int) $row['daily_limit']);
        $this->assertArrayHasKey('paused_at', $row);
        $this->assertArrayHasKey('spam_policy', $row);
        $this->assertNull($row['domain_id']);
    }
}
