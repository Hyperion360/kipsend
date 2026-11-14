<?php
namespace App\Tests\Provider;
use App\Provider\SesEventMapper;
use PHPUnit\Framework\TestCase;

final class SesEventMapperTest extends TestCase
{
    /** @return array<string,mixed> */
    private function mail(array $extra = [], string $name = 'X-Kipsend-Id', string $value = 'pub_123'): array
    {
        return ['mail' => ['messageId' => 'ses-id-1', 'timestamp' => '2026-11-14T10:00:00.000Z',
            'headers' => [['name' => 'From', 'value' => 'a@b.test'], ['name' => $name, 'value' => $value]],
            'commonHeaders' => ['messageId' => 'ses-id-1']] + $extra];
    }

    private function delivery(array $mail): array
    {
        return $mail + ['eventType' => 'Delivery', 'delivery' => ['timestamp' => '2026-11-14T10:00:05.000Z', 'recipients' => ['A@Dest.test'], 'smtpResponse' => '250 ok']];
    }

    public function test_delivery_maps_to_a_provider_sent_outcome(): void
    {
        $out = SesEventMapper::map($this->delivery($this->mail()));
        $this->assertCount(1, $out);
        $e = $out[0];
        $this->assertSame('outcome', $e['type']);
        $this->assertSame('sent', $e['kind']);
        $this->assertSame('a@dest.test', $e['to']);
        $this->assertTrue($e['provider']);
        $this->assertSame('ses-id-1', $e['qid']);
        $this->assertSame('pub_123', $e['public_id']);
        $this->assertSame('2026-11-14 10:00:05', $e['ts']);
        $this->assertSame('250 ok', $e['reply']);
        $this->assertArrayNotHasKey('late', $e);
    }

    public function test_header_name_is_case_insensitive(): void
    {
        $out = SesEventMapper::map($this->delivery($this->mail([], 'x-kipsend-id')));
        $this->assertSame('pub_123', $out[0]['public_id']);
    }

    public function test_notification_type_is_supported(): void
    {
        $e = $this->delivery($this->mail());
        $e['notificationType'] = $e['eventType'];
        unset($e['eventType']);
        $this->assertSame('sent', SesEventMapper::map($e)[0]['kind']);
    }

    public function test_no_header_means_no_event_and_ses_id_is_never_a_public_id(): void
    {
        $e = $this->delivery(['mail' => ['messageId' => 'ses-id-1', 'commonHeaders' => ['messageId' => 'ses-id-1']]]);
        $this->assertSame([], SesEventMapper::map($e));
        $e = $this->delivery($this->mail());
        unset($e['mail']['headers']);
        $this->assertSame([], SesEventMapper::map($e));
    }

    public function test_bad_header_values_are_rejected(): void
    {
        foreach ([str_repeat('a', 65), 'has space', 'a<b>', "a\nb", '', 'é'] as $v) {
            $this->assertSame([], SesEventMapper::map($this->delivery($this->mail([], 'X-Kipsend-Id', $v))), $v);
        }
        $this->assertCount(1, SesEventMapper::map($this->delivery($this->mail([], 'X-Kipsend-Id', str_repeat('a', 64)))));
    }

    private function bounce(string $type, ?string $status): array
    {
        $r = ['emailAddress' => 'Gone@Dest.test', 'diagnosticCode' => 'smtp; 550 5.1.1 no user'];
        if ($status !== null) $r['status'] = $status;
        return $this->mail() + ['eventType' => 'Bounce', 'bounce' => ['bounceType' => $type, 'timestamp' => '2026-11-14T10:01:00.000Z', 'bouncedRecipients' => [$r]]];
    }

    public function test_permanent_bounce(): void
    {
        $e = SesEventMapper::map($this->bounce('Permanent', '5.1.1'))[0];
        $this->assertSame('bounced', $e['kind']);
        $this->assertSame('5.1.1', $e['dsn']);
        $this->assertSame('smtp; 550 5.1.1 no user', $e['reply']);
        $this->assertTrue($e['late']);
        $this->assertTrue($e['provider']);
        $this->assertSame('gone@dest.test', $e['to']);
    }

    public function test_bounce_dsn_fallbacks(): void
    {
        $this->assertSame('5.0.0', SesEventMapper::map($this->bounce('Permanent', null))[0]['dsn']);
        $this->assertSame('4.2.2', SesEventMapper::map($this->bounce('Transient', '4.2.2'))[0]['dsn']);
        $this->assertSame('4.0.0', SesEventMapper::map($this->bounce('Transient', null))[0]['dsn']);
        $this->assertSame('5.0.0', SesEventMapper::map($this->bounce('Permanent', 'garbage'))[0]['dsn']);
    }

    public function test_complaint(): void
    {
        $e = $this->mail() + ['eventType' => 'Complaint', 'complaint' => ['complaintFeedbackType' => 'abuse', 'timestamp' => '2026-11-14T10:02:00.000Z']];
        $out = SesEventMapper::map($e);
        $this->assertCount(1, $out);
        $this->assertSame('complaint', $out[0]['type']);
        $this->assertSame('abuse', $out[0]['reply']);
        $this->assertSame('pub_123', $out[0]['public_id']);
        $this->assertTrue($out[0]['late']);
    }

    public function test_delivery_delay(): void
    {
        $e = $this->mail() + ['eventType' => 'DeliveryDelay', 'deliveryDelay' => ['timestamp' => '2026-11-14T10:03:00.000Z',
            'delayedRecipients' => [['emailAddress' => 'a@dest.test', 'status' => '4.4.1', 'diagnosticCode' => 'timeout']]]];
        $out = SesEventMapper::map($e);
        $this->assertSame('deferred', $out[0]['kind']);
        $this->assertSame('4.4.1', $out[0]['dsn']);
        unset($e['deliveryDelay']['delayedRecipients'][0]['status']);
        $this->assertSame('4.0.0', SesEventMapper::map($e)[0]['dsn']);
    }

    public function test_delivery_delay_without_headers_is_empty(): void
    {
        $e = ['eventType' => 'DeliveryDelay', 'mail' => ['messageId' => 'x'], 'deliveryDelay' => ['delayedRecipients' => [['emailAddress' => 'a@b.test']]]];
        $this->assertSame([], SesEventMapper::map($e));
    }

    public function test_reject(): void
    {
        $e = SesEventMapper::map($this->mail() + ['eventType' => 'Reject', 'reject' => ['reason' => 'Bad content']])[0];
        $this->assertSame('bounced', $e['kind']);
        $this->assertSame('5.7.1', $e['dsn']);
        $this->assertSame('Bad content', $e['reply']);
        $this->assertTrue($e['late']);
        $this->assertArrayNotHasKey('to', $e);
    }

    public function test_ignored_event_types(): void
    {
        foreach (['Send', 'Open', 'Click', 'Subscription', 'Rendering Failure', ''] as $t) {
            $this->assertSame([], SesEventMapper::map($this->mail() + ['eventType' => $t]), $t);
        }
    }

    public function test_untrusted_shapes_never_throw(): void
    {
        $junk = [
            [],
            ['eventType' => ['x'], 'mail' => 'str'],
            $this->mail() + ['eventType' => 'Delivery', 'delivery' => 'str'],
            $this->mail() + ['eventType' => 'Delivery', 'delivery' => ['recipients' => [['a'], null, 5, '', 'ok@x.test'], 'timestamp' => ['z'], 'smtpResponse' => ['no']]],
            $this->mail() + ['eventType' => 'Bounce', 'bounce' => ['bouncedRecipients' => ['str', null, ['emailAddress' => ['x']], ['emailAddress' => 'b@x.test', 'status' => ['1'], 'diagnosticCode' => ['d']]]]],
            $this->mail() + ['eventType' => 'Complaint', 'complaint' => 'str'],
            $this->mail() + ['eventType' => 'Reject', 'reject' => 'str'],
            $this->mail() + ['eventType' => 'DeliveryDelay', 'deliveryDelay' => ['delayedRecipients' => 'str']],
            ['eventType' => 'Delivery', 'mail' => ['messageId' => ['x'], 'headers' => [['name' => 'X-Kipsend-Id', 'value' => ['v']], 'str', null]]],
        ];
        foreach ($junk as $j) {
            $out = SesEventMapper::map($j);
            foreach ($out as $e) {
                $this->assertIsString($e['ts']);
                $this->assertTrue(($e['reply'] ?? null) === null || is_string($e['reply']));
                $this->assertNotSame('', $e['to'] ?? 'x');
            }
        }
        $d = SesEventMapper::map($junk[3]);
        $this->assertSame(['ok@x.test'], array_column($d, 'to'));
        $b = SesEventMapper::map($junk[4]);
        $this->assertSame(['b@x.test'], array_column($b, 'to'));
        $this->assertNull($b[0]['reply']);
    }

    public function test_huge_recipient_lists_are_capped(): void
    {
        $r = array_map(fn($i) => "u$i@x.test", range(1, 5000));
        $e = $this->mail() + ['eventType' => 'Delivery', 'delivery' => ['recipients' => $r]];
        $this->assertLessThanOrEqual(100, count(SesEventMapper::map($e)));
    }
}
