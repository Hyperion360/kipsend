<?php // tests/Dashboard/KeysTest.php
namespace App\Tests\Dashboard;

final class KeysTest extends DashboardTestCase
{
    private function send(string $key): int
    {
        // An empty JSON object passes authentication and then fails validation, so no mail is ever queued.
        return $this->guest->postJson('/v1/send', '{}', ['authorization' => 'Bearer ' . $key])->status;
    }

    public function test_a_new_key_is_shown_once_and_never_again(): void
    {
        $r = $this->admin->postWithToken('/keys/create', ['name' => 'Website', 'domain_id' => '1', 'daily_limit' => '50']);
        $this->assertSame(200, $r->status, 'rendered from the POST itself, not a redirect');
        $this->assertSame('no-store', $r->headers['Cache-Control']);
        $this->assertSame(1, preg_match('/ks_[0-9a-f]{40}/', $r->body, $m));
        $plain = $m[0];
        $this->assertNotSame(401, $this->send($plain), 'the shown key works');

        $list = $this->ok($this->admin->get('/keys'));
        $this->assertStringNotContainsString($plain, $list);
        $this->assertStringContainsString(substr($plain, 0, 9), $list, 'only the prefix remains');
        $this->assertStringContainsString('Website', $list);
        $this->assertStringContainsString('example.com', $list);
        $this->assertStringNotContainsString($plain, $this->ok($this->admin->get('/dashboard')));
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM api_keys WHERE key_hash = ?', [$plain])['n'], 'the database holds only a hash');
        $this->assertSame(50, (int) $this->db->one('SELECT daily_limit FROM api_keys')['daily_limit']);
    }

    public function test_create_rejects_bad_input(): void
    {
        foreach ([['name' => '', 'daily_limit' => '5'], ['name' => 'x', 'daily_limit' => '0'], ['name' => 'x', 'daily_limit' => 'lots'], ['name' => 'x', 'daily_limit' => '5', 'domain_id' => '99']] as $bad) {
            $this->assertSame(302, $this->admin->postWithToken('/keys/create', $bad)->status);
        }
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM api_keys')['n']);
    }

    public function test_revoking_makes_the_key_fail_on_the_send_endpoint(): void
    {
        $plain = $this->key('Old app');
        $this->assertNotSame(401, $this->send($plain));
        $r = $this->admin->postWithToken('/keys/revoke/1');
        $this->assertSame(302, $r->status);
        $this->assertSame(401, $this->send($plain));
        $list = $this->ok($this->admin->get('/keys'));
        $this->assertStringContainsString('Revoked', $list);
        $this->assertStringContainsString('The key was revoked', $list);
    }

    public function test_the_daily_limit_can_change_and_usage_shows(): void
    {
        $this->key('Busy', null, 10);
        for ($i = 0; $i < 8; $i++) $this->seedMessage("u$i", "u$i@dest.test", 'queued', gmdate('Y-m-d H:i:s'), 1, 1);
        $list = $this->ok($this->admin->get('/keys'));
        $this->assertMatchesRegularExpression('~<td class="ks-num">8 <span class="ks-badge ks-badge--warn">Near limit~', $list);
        $this->admin->postWithToken('/keys/limit/1', ['daily_limit' => '500']);
        $this->assertSame(500, (int) $this->db->one('SELECT daily_limit FROM api_keys')['daily_limit']);
        $this->admin->postWithToken('/keys/limit/1', ['daily_limit' => '-4']);
        $this->assertSame(500, (int) $this->db->one('SELECT daily_limit FROM api_keys')['daily_limit']);
        $this->assertStringNotContainsString('Near limit', $this->ok($this->admin->get('/keys')));
    }

    public function test_changing_a_key_that_is_gone_says_so_instead_of_reporting_success(): void
    {
        (new \App\Mail\ApiKeys($this->db))->create('Old app', null, 10);
        (new \App\Mail\ApiKeys($this->db))->revoke(1);
        // Key 1 is revoked and key 99 was never there.
        $changes = [
            ['/keys/limit/1', ['daily_limit' => '500'], 'The daily limit is now'],
            ['/keys/limit/99', ['daily_limit' => '500'], 'The daily limit is now'],
            ['/keys/spam/1', ['spam_policy' => 'warn', 'spam_min_score' => '40'], 'The content policy is now'],
            ['/keys/spam/99', ['spam_policy' => 'warn', 'spam_min_score' => '40'], 'The content policy is now'],
            ['/keys/revoke/1', [], 'The key was revoked. It stops'],
            ['/keys/revoke/99', [], 'The key was revoked. It stops'],
        ];
        foreach ($changes as [$path, $fields, $success]) {
            $this->assertSame(302, $this->admin->postWithToken($path, $fields)->status, $path);
            $list = $this->ok($this->admin->get('/keys'));
            $this->assertStringNotContainsString($success, $list, $path);
            $this->assertStringContainsString('That key does not exist or is already revoked, so nothing changed.', $list, $path);
        }
        $this->assertSame(10, (int) $this->db->one('SELECT daily_limit FROM api_keys')['daily_limit']);
    }

    public function test_a_key_that_used_its_whole_limit_says_so_on_both_screens(): void
    {
        $this->key('Busy', null, 5);
        for ($i = 0; $i < 4; $i++) $this->seedMessage("u$i", "u$i@dest.test", 'queued', gmdate('Y-m-d H:i:s'), 1, 1);
        $this->assertStringContainsString('<span class="ks-badge ks-badge--warn">Near limit</span>', $this->ok($this->admin->get('/keys')));
        $this->assertStringContainsString('<span class="ks-badge ks-badge--warn">Near limit</span>', $this->ok($this->admin->get('/dashboard')));
        $this->seedMessage('u4', 'u4@dest.test', 'queued', gmdate('Y-m-d H:i:s'), 1, 1);
        $this->assertStringContainsString('<span class="ks-badge ks-badge--warn">At limit</span>', $this->ok($this->admin->get('/keys')));
        $this->assertStringContainsString('<span class="ks-badge ks-badge--warn">At limit</span>', $this->ok($this->admin->get('/dashboard')));
    }

    public function test_a_second_live_key_with_the_same_name_is_refused_with_a_clear_message(): void
    {
        $this->admin->postWithToken('/keys/create', ['name' => 'Website', 'daily_limit' => '50']);
        $r = $this->admin->postWithToken('/keys/create', ['name' => 'website', 'daily_limit' => '50']);
        $this->assertSame(302, $r->status);
        $this->assertStringContainsString('already exists', $this->ok($this->admin->get('/keys')));
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) AS n FROM api_keys')['n']);
    }

    public function test_a_revoked_keys_name_can_be_used_again_and_resume_finds_only_the_live_key(): void
    {
        $keys = new \App\Mail\ApiKeys($this->db);
        $keys->create('Website');
        $keys->revoke(1);
        $keys->create('Website');
        $this->db->query("UPDATE api_keys SET paused_at = '2026-11-01 00:00:00', paused_reason = 'x'");
        $breaker = new \App\Ops\CircuitBreaker($this->db, new \App\Ops\Alerts($this->db, new \App\Ops\Notifier(new \App\Mail\Sendmail('/bin/false'), '', '', '')));
        $this->assertSame(1, $breaker->resume('key', 'WEBSITE'), 'one live key matches, whatever the case');
        $this->assertNull($this->db->one('SELECT paused_at FROM api_keys WHERE id = 2')['paused_at']);
        $this->assertNotNull($this->db->one('SELECT paused_at FROM api_keys WHERE id = 1')['paused_at'], 'the revoked key is left alone');
    }

    public function test_the_unique_index_rejects_duplicates_even_if_the_check_is_skipped(): void
    {
        (new \App\Mail\ApiKeys($this->db))->create('Site');
        $this->expectException(\PDOException::class);
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, daily_limit, created_at) VALUES ('SITE','ks_x','h2',1,'2026-01-01 00:00:00')");
    }

    public function test_the_migration_renames_existing_duplicates_instead_of_failing(): void
    {
        $db = (new \Kip\App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:']]))->container->make(\Kip\Database::class);
        $root = dirname(__DIR__, 2) . '/app/migrations/';
        foreach (glob($root . '*.php') as $f) if (basename($f) < '100') (require $f)->up($db);
        foreach (['a', 'b', 'c'] as $i => $h) {
            $db->query("INSERT INTO api_keys (name, key_prefix, key_hash, daily_limit, created_at) VALUES ('Site','ks_x',?,1,'2026-01-01 00:00:00')", [$h]);
        }
        (require $root . '100_unique_api_key_names.php')->up($db);
        $names = array_column($db->all('SELECT name FROM api_keys ORDER BY id'), 'name');
        $this->assertSame(['Site', 'Site #2', 'Site #3'], $names);
    }
}
