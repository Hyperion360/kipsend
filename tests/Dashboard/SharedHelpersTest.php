<?php // tests/Dashboard/SharedHelpersTest.php
namespace App\Tests\Dashboard;
use App\Dashboard\{DomainList, Gate, Page, SuppressionList};
use Kip\{Session, View};

/** Small rules that several dashboard screens share. */
final class SharedHelpersTest extends DashboardTestCase
{
    public function test_a_domain_is_found_by_its_number_and_a_gone_one_is_not(): void
    {
        $list = new DomainList($this->db);

        $this->assertSame(['id' => 1, 'name' => 'example.com'], $list->byId(1));
        $this->assertNull($list->byId(99));
    }

    public function test_a_page_that_shows_a_secret_is_not_stored_by_the_browser(): void
    {
        $response = Page::secret('<p>ks_live_abc</p>');

        $this->assertSame(200, $response->status);
        $this->assertSame('no-store', $response->headers['Cache-Control']);
    }

    public function test_an_address_that_can_be_suppressed_has_the_shape_of_one_and_fits(): void
    {
        $this->assertTrue(SuppressionList::isAddress('a@example.com'));
        $this->assertFalse(SuppressionList::isAddress('not an address'));
        $this->assertFalse(SuppressionList::isAddress(''));
        $this->assertFalse(SuppressionList::isAddress(str_repeat('a', 64) . '@' . str_repeat('b', 200) . '.com'));
    }
}
