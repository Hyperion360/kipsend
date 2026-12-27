<?php // tests/Controllers/DomainsAndSettingsEdgeCasesTest.php
namespace App\Tests\Controllers;
use App\Dns\Resolver;
use App\Ops\Services;
use App\Tests\Dashboard\DashboardTestCase;
use Kip\Testing\TestClient;

/** Wrong ids, wrong roles, broken lookups and repeated submits on the domain and settings screens. */
final class DomainsAndSettingsEdgeCasesTest extends DashboardTestCase
{
    /** @return array{kind:string,text:string} */
    private function flash(TestClient $c): array
    {
        $f = $c->session->get('ks_flash');
        $this->assertIsArray($f, 'a notice was expected');
        return $f;
    }

    private function brokenResolver(): void
    {
        $cfg = ['kipsend' => ['server_ip' => '192.0.2.10', 'helo_name' => 'mail.sender.test', 'dkim_dir' => $this->tmp . '/dkim',
            'postfix_dir' => $this->tmp . '/postfix', 'postmap_bin' => '', 'sendmail' => '/bin/false', 'breaker' => [], 'warmup_start' => 50]];
        $boom = new Resolver(function (string $name, string $type): array { throw new \RuntimeException(str_repeat('resolver exploded ', 30)); });
        $this->app->container->instance(Services::class, new Services($this->db, $cfg, ['resolver' => $boom, 'probe' => fn () => true,
            'shell' => fn () => ['code' => 0, 'out' => '']]));
    }

    public function test_a_failing_lookup_is_reported_in_a_notice_not_a_server_error(): void
    {
        $this->brokenResolver();
        $r = $this->admin->postWithToken('/domains/check/1');
        $this->assertSame(302, $r->status);
        $this->assertSame('/domains/show/1', $r->headers['Location'] ?? null);
        $f = $this->flash($this->admin);
        $this->assertSame('error', $f['kind']);
        $this->assertStringStartsWith('The checks could not finish: resolver exploded', $f['text']);
        $this->assertLessThanOrEqual(strlen('The checks could not finish: ') + 200, strlen($f['text']), 'the message is cut so a long error cannot flood the page');
    }

    public function test_run_all_checks_collects_every_failure_and_stays_on_the_settings_page(): void
    {
        $this->brokenResolver();
        $r = $this->admin->postWithToken('/settings/checks');
        $this->assertSame(302, $r->status);
        $this->assertSame('/settings', $r->headers['Location'] ?? null);
        $f = $this->flash($this->admin);
        $this->assertSame('error', $f['kind']);
        $this->assertStringContainsString('domain checks failed: ', $f['text']);
        $this->assertStringContainsString('blocklist check', $f['text'], 'one broken job does not stop the others');
        $this->assertStringEndsWith('.', $f['text']);
        $this->assertLessThan(3 * (160 + 40), strlen($f['text']));
    }

    public function test_a_notice_is_shown_once_then_gone(): void
    {
        $this->admin->postWithToken('/domains/activate/9999');
        $first = $this->admin->get('/domains')->body;
        $this->assertStringContainsString('That domain no longer exists.', $first);
        $this->assertStringNotContainsString('That domain no longer exists.', $this->admin->get('/domains')->body);
    }

    public function test_unknown_malformed_and_zero_ids_all_get_the_same_not_found_handling(): void
    {
        foreach (['9999', '0', 'abc', '1abc'] as $id) {
            $show = $this->admin->get("/domains/show/$id");
            if ($id === '1abc') {
                $this->assertSame(200, $show->status, 'a numeric prefix reads as that id');
                continue;
            }
            $this->assertSame(404, $show->status, $id);
            foreach (['check', 'activate', 'deactivate'] as $action) {
                $this->admin->postWithToken("/domains/$action/$id");
                $this->assertSame('error', $this->flash($this->admin)['kind'], "$action $id");
                $this->admin->session->forget('ks_flash');
            }
        }
    }

    public function test_key_generation_for_a_missing_domain_is_refused_with_a_reason(): void
    {
        $before = (int) $this->db->one('SELECT COUNT(*) n FROM dkim_keys')['n'];
        foreach (['generatekey', 'activatekey'] as $action) {
            $r = $this->admin->postWithToken("/domains/$action/9999");
            $this->assertSame('/domains/show/9999', $r->headers['Location'] ?? null);
            $f = $this->flash($this->admin);
            $this->assertSame('error', $f['kind'], $action);
            $this->assertNotSame('', $f['text']);
        }
        $this->assertSame($before, (int) $this->db->one('SELECT COUNT(*) n FROM dkim_keys')['n']);
        $this->assertSame([], glob($this->tmp . '/dkim/*'), 'no private key file was written');
    }

    public function test_the_added_notice_names_the_domain_as_it_is_stored(): void
    {
        $this->admin->postWithToken('/domains/add', ['name' => 'Shop.Example.org.']);
        $this->assertStringContainsString('shop.example.org was added as pending', $this->flash($this->admin)['text']);
    }

    public function test_adding_normalises_the_name_and_a_repeat_submit_is_a_duplicate_notice(): void
    {
        $this->admin->postWithToken('/domains/add', ['name' => "  Shop.Example.ORG \n", 'bounce_domain' => 'bounces.shop.example.org']);
        $this->assertSame('ok', $this->flash($this->admin)['kind']);
        $this->assertStringContainsString('shop.example.org was added as pending', $this->flash($this->admin)['text']);
        $this->assertSame('pending', $this->db->one("SELECT status FROM domains WHERE name = 'shop.example.org'")['status']);
        $this->admin->postWithToken('/domains/add', ['name' => 'SHOP.example.org', 'bounce_domain' => 'bounces.shop.example.org']);
        $this->assertSame('error', $this->flash($this->admin)['kind']);
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) n FROM domains WHERE name = 'shop.example.org'")['n']);
    }

    public function test_an_empty_form_adds_nothing(): void
    {
        $before = (int) $this->db->one('SELECT COUNT(*) n FROM domains')['n'];
        $this->admin->postWithToken('/domains/add', []);
        $this->assertSame('error', $this->flash($this->admin)['kind']);
        $this->assertSame($before, (int) $this->db->one('SELECT COUNT(*) n FROM domains')['n']);
    }

    public function test_deactivating_twice_is_not_an_error_and_a_disabled_domain_can_come_back(): void
    {
        (new \App\Dns\DkimKeys($this->db, $this->tmp . '/dkim'))->generate(1, 'example.com', 'ks202611');
        $this->admin->postWithToken('/domains/deactivate/1');
        $this->assertSame('disabled', $this->db->one('SELECT status FROM domains WHERE id = 1')['status']);
        $this->admin->postWithToken('/domains/deactivate/1');
        $this->assertSame('disabled', $this->db->one('SELECT status FROM domains WHERE id = 1')['status']);
        $this->admin->postWithToken('/domains/activate/1');
        $this->assertSame('active', $this->db->one('SELECT status FROM domains WHERE id = 1')['status']);
    }

    public function test_every_domain_and_settings_write_is_closed_to_members_and_guests_and_changes_nothing(): void
    {
        $writes = ['/domains/add' => ['name' => 'x.example.org', 'bounce_domain' => 'b.x.example.org'], '/domains/activate/2' => [], '/domains/deactivate/1' => [],
            '/domains/check/1' => [], '/domains/generatekey/1' => [], '/domains/activatekey/1' => [], '/settings/resume' => ['kind' => 'domain', 'id' => '1'], '/settings/checks' => []];
        foreach ($writes as $path => $data) {
            $this->assertSame(403, $this->member->postWithToken($path, $data)->status, "member $path");
            $r = $this->guest->post($path, $data);
            $this->assertSame(302, $r->status, "guest $path");
            $this->assertSame('/auth/login', $r->headers['Location'] ?? null);
        }
        $this->assertSame(['active', 'pending'], array_column($this->db->all('SELECT status FROM domains ORDER BY id'), 'status'));
        $this->assertSame(2, (int) $this->db->one('SELECT COUNT(*) n FROM domains')['n']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM dns_checks')['n']);
    }

    public function test_an_admin_post_without_the_session_token_is_refused(): void
    {
        $this->assertSame(403, $this->admin->post('/domains/deactivate/1')->status);
        $this->assertSame(403, $this->admin->post('/settings/checks', ['_token' => 'wrong'])->status);
        $this->assertSame('active', $this->db->one('SELECT status FROM domains WHERE id = 1')['status']);
    }

    public function test_resume_with_missing_zero_negative_and_text_ids_names_no_sender(): void
    {
        foreach ([[], ['kind' => 'domain'], ['kind' => 'domain', 'id' => '0'], ['kind' => 'domain', 'id' => '-1'], ['kind' => 'key', 'id' => 'abc'], ['kind' => 'KEY', 'id' => '1'], ['id' => '1']] as $post) {
            $this->admin->postWithToken('/settings/resume', $post);
            $f = $this->flash($this->admin);
            $this->assertSame('error', $f['kind'], json_encode($post));
            $this->admin->session->forget('ks_flash');
        }
    }

    public function test_resume_works_once_then_says_the_sender_was_not_paused(): void
    {
        $this->db->query("UPDATE domains SET paused_at = '2026-11-07 10:00:00', paused_reason = 'bounces' WHERE id = 1");
        $this->admin->postWithToken('/settings/resume', ['kind' => 'domain', 'id' => '1']);
        $this->assertSame('ok', $this->flash($this->admin)['kind']);
        $this->admin->postWithToken('/settings/resume', ['kind' => 'domain', 'id' => '1']);
        $f = $this->flash($this->admin);
        $this->assertSame(['error', 'example.com was not paused.'], [$f['kind'], $f['text']]);
    }
}
