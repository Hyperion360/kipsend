<?php // tests/Provider/Acs/AcsEventMapperTest.php
namespace App\Tests\Provider\Acs;
use App\Provider\Acs\AcsEventMapper;
use PHPUnit\Framework\TestCase;

/** One Event Grid delivery report maps to exactly one LogProcessor outcome, or none. */
final class AcsEventMapperTest extends TestCase
{
    private function report(string $status, array $data = []): array
    {
        return ['eventType' => 'Microsoft.Communication.EmailDeliveryReportReceived', 'subject' => 'sender/s@example.com/message/op-1',
            'data' => $data + ['sender' => 's@example.com', 'recipient' => ' A@Dest.test ', 'messageId' => 'op-1', 'status' => $status,
                'deliveryAttemptTimeStamp' => '2026-11-15T00:22:20.2855749+00:00']];
    }

    public function testDeliveredMapsToAProviderSentOutcome(): void
    {
        $e = AcsEventMapper::map($this->report('Delivered', ['deliveryStatusDetails' => ['statusMessage' => '250 ok']]));
        $this->assertCount(1, $e);
        $this->assertSame('outcome', $e[0]['type']);
        $this->assertSame('sent', $e[0]['kind']);
        $this->assertTrue($e[0]['provider']);
        $this->assertSame('op-1', $e[0]['qid']);
        $this->assertSame('a@dest.test', $e[0]['to']);
        $this->assertSame('acs', $e[0]['relay']);
        $this->assertSame('250 ok', $e[0]['reply']);
        $this->assertSame('2026-11-15 00:22:20', $e[0]['ts']);
        $this->assertArrayNotHasKey('dsn', $e[0]);
    }

    public function testBouncedCarriesTheDsnFromTheStatusMessage(): void
    {
        $e = AcsEventMapper::map($this->report('Bounced', ['deliveryStatusDetails' => ['statusMessage' => '550 5.1.1 user unknown']]));
        $this->assertSame('bounced', $e[0]['kind']);
        $this->assertSame('5.1.1', $e[0]['dsn']);
        $this->assertTrue($e[0]['late']);
    }

    public function testABounceWithoutADsnIsGeneric(): void
    {
        $e = AcsEventMapper::map($this->report('Bounced', ['deliveryStatusDetails' => ['statusMessage' => 'no numbers here']]));
        $this->assertSame('5.0.0', $e[0]['dsn']);
        $none = AcsEventMapper::map($this->report('Bounced'));
        $this->assertSame('5.0.0', $none[0]['dsn']);
        $this->assertNull($none[0]['reply']);
    }

    /** Suppressed, FilteredSpam and Quarantined blame content or policy, never the address: DSN 5.7.1. */
    public function testPolicyBouncesUseDsn571(): void
    {
        foreach (['Suppressed', 'FilteredSpam', 'Quarantined'] as $status) {
            $e = AcsEventMapper::map($this->report($status, ['deliveryStatusDetails' => ['statusMessage' => '550 4.2.1 blocked']]));
            $this->assertSame('bounced', $e[0]['kind'], $status);
            $this->assertSame('5.7.1', $e[0]['dsn'], $status);
            $this->assertTrue($e[0]['late'], $status);
        }
    }

    public function testFailedFailsTheMessageAndBlamesNothing(): void
    {
        $e = AcsEventMapper::map($this->report('Failed'));
        $this->assertSame('failed', $e[0]['kind']);
        $this->assertTrue($e[0]['late']);
        $this->assertArrayNotHasKey('dsn', $e[0]);
        $this->assertArrayNotHasKey('provider', $e[0]);
    }

    public function testExpandedAndUnknownStatusesCarryNoOutcome(): void
    {
        $this->assertSame([], AcsEventMapper::map($this->report('Expanded')));
        $this->assertSame([], AcsEventMapper::map($this->report('SomethingNew')));
    }

    public function testADifferentEventTypeIsNotMapped(): void
    {
        $e = $this->report('Delivered');
        $e['eventType'] = 'Microsoft.Communication.EmailEngagementTrackingReportReceived';
        $this->assertSame([], AcsEventMapper::map($e));
        $this->assertSame([], AcsEventMapper::map([]));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hostileIds')]
    public function testAHostileMessageIdCarriesNoOutcome(mixed $messageId): void
    {
        $this->assertSame([], AcsEventMapper::map($this->report('Delivered', ['messageId' => $messageId])));
    }

    public static function hostileIds(): array
    {
        return ['spaces' => ['x y'], 'too long' => [str_repeat('a', 200)], 'an array' => [['x']], 'empty' => ['']];
    }

    public function testANonStringRecipientCarriesNoOutcome(): void
    {
        $this->assertSame([], AcsEventMapper::map($this->report('Delivered', ['recipient' => ['a@dest.test']])));
        $this->assertSame([], AcsEventMapper::map($this->report('Delivered', ['recipient' => null])));
    }

    public function testAHostileOrMissingTimestampFallsBackToNow(): void
    {
        $e = AcsEventMapper::map($this->report('Delivered', ['deliveryAttemptTimeStamp' => ['nope']]));
        $this->assertSame(gmdate('Y-m-d H:i:s'), $e[0]['ts']);
        $e = AcsEventMapper::map($this->report('Delivered', ['deliveryAttemptTimeStamp' => 'not a date']));
        $this->assertSame(gmdate('Y-m-d H:i:s'), $e[0]['ts']);
    }

    /** A future timestamp would land in daily_stats and messages.updated_at as-is; it is clamped to now. */
    public function testAFutureTimestampIsClampedToNow(): void
    {
        $e = AcsEventMapper::map($this->report('Delivered', ['deliveryAttemptTimeStamp' => '9999-12-31T00:00:00+00:00']));
        $this->assertSame(gmdate('Y-m-d H:i:s'), $e[0]['ts']);
        $e = AcsEventMapper::map($this->report('Delivered', ['deliveryAttemptTimeStamp' => gmdate('Y-m-d\TH:i:sP', time() + 3600)]));
        $this->assertSame(gmdate('Y-m-d H:i:s'), $e[0]['ts']);
    }

    public function testAHostileReplyIsCutAndSafe(): void
    {
        $e = AcsEventMapper::map($this->report('Delivered', ['deliveryStatusDetails' => ['statusMessage' => str_repeat('r', 600)]]));
        $this->assertSame(500, strlen($e[0]['reply']));
    }


    public function testALongStatusMessageIsCutBetweenCharacters(): void
    {
        $e = AcsEventMapper::map($this->report('Bounced', ['deliveryStatusDetails' => ['statusMessage' => 'x' . str_repeat('é', 400)]]));
        $this->assertTrue(mb_check_encoding($e[0]['reply'], 'UTF-8'));
        $this->assertSame(499, strlen($e[0]['reply']));
    }
}
