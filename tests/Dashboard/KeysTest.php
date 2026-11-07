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
}
