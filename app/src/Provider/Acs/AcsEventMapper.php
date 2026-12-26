<?php // app/src/Provider/Acs/AcsEventMapper.php
namespace App\Provider\Acs;

/**
 * Maps one Event Grid email event to LogProcessor events. Pure: every read is
 * type-checked, hostile fields produce no event, and only delivery reports map.
 * ACS events carry no public_id: LogProcessor resolves them through queue_links.
 */
final class AcsEventMapper
{
    private const REPORT = 'Microsoft.Communication.EmailDeliveryReportReceived';

    /** Whether a value is an id ACS could have given a message. */
    public static function isMessageId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $id) === 1;
    }

    /** @return list<array<string,mixed>> */
    public static function map(array $event): array
    {
        if (($event['eventType'] ?? null) !== self::REPORT) return [];
        $data = $event['data'] ?? null;
        if (!is_array($data)) return [];
        $messageId = $data['messageId'] ?? null;
        if (!self::isMessageId($messageId)) return [];
        $recipient = $data['recipient'] ?? null;
        if (!is_string($recipient)) return [];
        $recipient = strtolower(trim($recipient));
        $status = $data['status'] ?? null;
        if (!is_string($status)) return [];
        // A status message is the provider's own text: quoted back in the timeline, cut to 500.
        $statusMessage = is_string($data['deliveryStatusDetails']['statusMessage'] ?? null) ? $data['deliveryStatusDetails']['statusMessage'] : null;

        // Bounces that blame the content or the address's history (not a dead address) use
        // 5.7.1: it fails the message, never adds a suppression.
        $kind = match ($status) {
            'Delivered' => 'sent',
            'Bounced', 'Suppressed', 'FilteredSpam', 'Quarantined' => 'bounced',
            'Failed' => 'failed',
            // Expanded (a list grew before delivery) and anything new carry no outcome.
            default => null,
        };
        if ($kind === null) return [];

        $out = ['type' => 'outcome', 'kind' => $kind, 'qid' => $messageId, 'to' => $recipient,
            'reply' => $statusMessage === null ? null : mb_strcut($statusMessage, 0, 500, 'UTF-8'), 'relay' => 'acs',
            // Azure's live payload spells it deliveryAttemptTimestamp; the capital-S form is kept for safety.
            'ts' => self::ts($data['deliveryAttemptTimestamp'] ?? $data['deliveryAttemptTimeStamp'] ?? null)];
        if ($kind === 'sent') {
            $out['provider'] = true;
        } elseif ($kind === 'bounced') {
            $out['late'] = true;
            if ($status === 'Bounced') {
                // A real DSN in the status message is kept; without one the bounce is generic.
                $out['dsn'] = is_string($statusMessage) && preg_match('/\b([245]\.\d{1,3}\.\d{1,3})\b/', $statusMessage, $m) === 1 ? $m[1] : '5.0.0';
            } else {
                // Suppressed, FilteredSpam and Quarantined: content or policy, not a dead address.
                $out['dsn'] = '5.7.1';
            }
        } else {
            $out['late'] = true;
        }
        return [$out];
    }

    /** The report's attempt time in UTC, or now when it is missing, unreadable, or in the future. */
    private static function ts(mixed $value): string
    {
        $t = is_string($value) ? strtotime($value) : false;
        // A future timestamp would land verbatim in message_events, messages.updated_at and
        // the daily_stats day key; a clock-skewed second is folded to now with the same call.
        if ($t === false || $t > time()) $t = time();
        return gmdate('Y-m-d H:i:s', $t);
    }
}
