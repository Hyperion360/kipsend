<?php // tests/Controllers/HomeControllerEdgeCasesTest.php
namespace App\Tests\Controllers;
use App\Tests\Dashboard\DashboardTestCase;

/** The landing page: it must stay session-free for guests and show the admin links only to admins. */
final class HomeControllerEdgeCasesTest extends DashboardTestCase
{
    public function test_a_cookieless_guest_gets_the_page_without_a_session_or_a_logout_form(): void
    {
        $r = $this->guest->get('/');
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('/auth/login', $r->body);
        $this->assertStringNotContainsString('/auth/logout', $r->body);
        $this->assertStringNotContainsString('/dashboard', $r->body);
        $this->assertArrayNotHasKey('Set-Cookie', $r->headers, 'a guest page must stay cacheable');
        $this->assertNull($this->guest->session->get('user_id'));
    }

    public function test_a_guest_with_a_stale_cookie_is_still_a_guest(): void
    {
        $this->guest->cookie('PHPSESSID', 'stale');
        $r = $this->guest->get('/');
        $this->assertSame(200, $r->status);
        $this->assertStringNotContainsString('/auth/logout', $r->body);
        $this->assertStringNotContainsString('/settings', $r->body);
    }

    public function test_a_member_sees_log_out_but_no_admin_links(): void
    {
        $r = $this->member->get('/');
        $this->assertStringContainsString('/auth/logout', $r->body);
        $this->assertStringNotContainsString('href="/settings"', $r->body);
        $this->assertStringNotContainsString('href="/admin"', $r->body);
    }

    public function test_an_admin_sees_every_dashboard_link_and_a_logout_form_with_a_token(): void
    {
        $r = $this->admin->get('/');
        foreach (['/dashboard', '/messages', '/suppressions', '/keys', '/domains', '/webhooks', '/settings', '/admin'] as $link) {
            $this->assertStringContainsString('href="' . $link . '"', $r->body, $link);
        }
        $this->assertStringContainsString('value="' . $this->admin->csrfToken() . '"', $r->body);
    }

    public function test_a_deleted_user_with_a_live_session_gets_no_admin_links(): void
    {
        $this->db->query('DELETE FROM users WHERE id = 1');
        $r = $this->admin->get('/');
        $this->assertSame(200, $r->status);
        $this->assertStringNotContainsString('href="/admin"', $r->body);
    }

    public function test_the_landing_page_names_this_product_not_the_framework_starter(): void
    {
        foreach ([$this->guest, $this->member, $this->admin] as $client) {
            $body = $client->get('/')->body;
            $this->assertStringContainsString('<h1>Kipsend</h1>', $body);
            $this->assertStringNotContainsString('skeleton', $body);
        }
    }

    public function test_the_home_alias_and_extra_segments_are_not_pages(): void
    {
        $this->assertSame(404, $this->guest->get('/home')->status);
        $this->assertSame(404, $this->guest->get('/home/index')->status);
    }
}
