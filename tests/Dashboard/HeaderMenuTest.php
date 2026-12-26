<?php // tests/Dashboard/HeaderMenuTest.php
namespace App\Tests\Dashboard;

/** The header carries the links twice: in a row for wide screens and behind "Menu" for phones. CSS shows one. */
final class HeaderMenuTest extends DashboardTestCase
{
    private const PAGES = ['/dashboard', '/messages', '/suppressions', '/keys', '/domains', '/webhooks', '/provider', '/settings', '/admin'];

    private function between(string $html, string $open, string $close): string
    {
        $from = strpos($html, $open);
        $this->assertNotFalse($from, "no $open");
        return substr($html, $from, strpos($html, $close, $from) - $from);
    }

    public function test_the_phone_menu_and_the_wide_row_offer_the_same_pages(): void
    {
        $body = $this->admin->get('/keys')->body;
        $menu = $this->between($body, '<details class="ks-menu">', '</details>');
        $row = $this->between($body, '<div class="ks-links">', '</div>');
        $this->assertStringContainsString('<summary>Menu</summary>', $menu);
        foreach (self::PAGES as $path) {
            $this->assertStringContainsString('href="' . $path . '"', $menu);
            $this->assertStringContainsString('href="' . $path . '"', $row);
        }
        $this->assertStringContainsString('href="/keys" aria-current="page"', $menu);
        $this->assertStringContainsString('href="/keys" aria-current="page"', $row);
    }

    public function test_a_visitor_has_no_menu(): void
    {
        $this->assertStringNotContainsString('ks-menu', $this->guest->get('/auth/login')->body);
    }
}
