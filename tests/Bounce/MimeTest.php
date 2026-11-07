<?php // tests/Bounce/MimeTest.php
namespace App\Tests\Bounce;
use App\Mail\Bounce\Mime;
use PHPUnit\Framework\TestCase;

final class MimeTest extends TestCase
{
    public function test_a_flood_of_boundary_lines_yields_a_bounded_number_of_parts(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=b\n\n" . str_repeat("--b\nx\n", 200_000);
        $leaves = Mime::leaves(Mime::parse($raw));
        $this->assertLessThanOrEqual(100, count($leaves));
        $this->assertGreaterThan(0, count($leaves));
    }

    public function test_nested_multiparts_share_one_budget(): void
    {
        $inner = "Content-Type: multipart/mixed; boundary=in\n\n" . str_repeat("--in\nx\n", 90) . "--in--\n";
        $outer = "Content-Type: multipart/mixed; boundary=out\n\n" . str_repeat("--out\n" . $inner . "\n", 90) . "--out--\n";
        $this->assertLessThanOrEqual(100, count(Mime::leaves(Mime::parse($outer))), '90 x 90 parts must not all be read');
    }

    public function test_an_ordinary_report_is_read_in_full(): void
    {
        $raw = "Content-Type: multipart/report; boundary=r\n\n--r\nContent-Type: text/plain\n\nhello\n--r\nContent-Type: message/delivery-status\n\nStatus: 5.1.1\n--r--\n";
        $this->assertCount(2, Mime::leaves(Mime::parse($raw)));
    }
}
