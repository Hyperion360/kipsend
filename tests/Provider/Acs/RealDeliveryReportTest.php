<?php // tests/Provider/Acs/RealDeliveryReportTest.php
namespace App\Tests\Provider\Acs;
use App\Provider\Acs\AcsEventMapper;
use PHPUnit\Framework\TestCase;

/** The mapper reads a REAL Event Grid delivery report captured in the 2026-11-16 live test, byte for byte. */
final class RealDeliveryReportTest extends TestCase
{
    public function testTheLivePayloadMapsIncludingItsLowercaseTimestampField(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/fixtures/acs/delivery-report-delivered.json');
        $this->assertNotFalse($raw, 'the captured fixture must exist');
        $events = json_decode($raw, true);
        $this->assertIsArray($events);
        $mapped = AcsEventMapper::map($events[0]);
        $this->assertCount(1, $mapped, 'a live Delivered report maps to one outcome');
        $this->assertSame('outcome', $mapped[0]['type']);
        $this->assertSame('sent', $mapped[0]['kind']);
        $this->assertSame('52060307-c46e-4ee1-b0d8-232068626ad6', $mapped[0]['qid'], 'the event messageId is the Operation-Id Azure echoed');
        $this->assertSame('user@example.com', $mapped[0]['to']);
        $this->assertSame('2026-11-16 03:17:09', $mapped[0]['ts'], 'the lowercase deliveryAttemptTimestamp field must be read');
    }
}
