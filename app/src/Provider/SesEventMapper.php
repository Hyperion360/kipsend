<?php // app/src/Provider/SesEventMapper.php
namespace App\Provider;

/**
 * Pure translation from one Amazon SES event to the event arrays LogProcessor
 * already applies. It decides nothing about suppression or status; Classifier
 * and LogProcessor do that, the same as for Postfix log lines.
 *
 * The input is signed but still untrusted JSON: every read checks its type, and
 * a malformed piece is skipped instead of throwing or producing a bad event.
 */
final class SesEventMapper
{
    /** A message has a handful of recipients; anything beyond this is not ours. */
    private const MAX_RECIPIENTS = 100;

    /** @param array<string,mixed> $e decoded SES event @return list<array<string,mixed>> */
    public static function map(array $e): array
    {
        $type = self::str($e['eventType'] ?? null) ?? self::str($e['notificationType'] ?? null) ?? '';
        $mail = self::arr($e['mail'] ?? null);
        $pid = self::publicId($mail);
        $qid = self::str($mail['messageId'] ?? null) ?? '';
        if ($pid === null || $qid === '') return [];
        $base = ['type' => 'outcome', 'public_id' => $pid, 'qid' => $qid, 'relay' => 'ses', 'provider' => true];
        // SES can report a bounce minutes after a Delivery; 'late' lets it overwrite a delivered status (see LogProcessor::FINAL).
        $late = ['late' => true];

        switch ($type) {
            case 'Delivery':
                $d = self::arr($e['delivery'] ?? null);
                $reply = self::str($d['smtpResponse'] ?? null);
                $ts = self::ts($d['timestamp'] ?? null);
                $out = [];
                foreach (self::list($d['recipients'] ?? null) as $to) {
                    $to = self::addr($to);
                    if ($to !== '') $out[] = $base + ['kind' => 'sent', 'to' => $to, 'reply' => $reply, 'ts' => $ts];
                }
                return $out;
            case 'Bounce':
                $b = self::arr($e['bounce'] ?? null);
                $fallback = ($b['bounceType'] ?? null) === 'Permanent' ? '5.0.0' : '4.0.0';
                $ts = self::ts($b['timestamp'] ?? null);
                $out = [];
                foreach (self::list($b['bouncedRecipients'] ?? null) as $r) {
                    $r = self::arr($r);
                    $to = self::addr($r['emailAddress'] ?? null);
                    if ($to === '') continue;
                    $out[] = $base + $late + ['kind' => 'bounced', 'to' => $to, 'dsn' => self::dsn($r['status'] ?? null, $fallback),
                        'reply' => self::str($r['diagnosticCode'] ?? null), 'ts' => $ts];
                }
                return $out;
            case 'Complaint':
                $c = self::arr($e['complaint'] ?? null);
                return [['type' => 'complaint', 'public_id' => $pid, 'qid' => $qid, 'late' => true,
                    'reply' => self::str($c['complaintFeedbackType'] ?? null) ?? 'complaint', 'ts' => self::ts($c['timestamp'] ?? null)]];
            case 'DeliveryDelay':
                $d = self::arr($e['deliveryDelay'] ?? null);
                $ts = self::ts($d['timestamp'] ?? null);
                $out = [];
                foreach (self::list($d['delayedRecipients'] ?? null) as $r) {
                    $r = self::arr($r);
                    $to = self::addr($r['emailAddress'] ?? null);
                    if ($to === '') continue;
                    $out[] = $base + ['kind' => 'deferred', 'to' => $to, 'dsn' => self::dsn($r['status'] ?? null, '4.0.0'),
                        'reply' => self::str($r['diagnosticCode'] ?? null), 'ts' => $ts];
                }
                return $out;
            case 'Reject':
                $reject = self::arr($e['reject'] ?? null);
                return [$base + $late + ['kind' => 'bounced', 'dsn' => '5.7.1', 'reply' => self::str($reject['reason'] ?? null) ?? 'Rejected by SES',
                    'ts' => self::ts($mail['timestamp'] ?? null)]];
            default:
                return [];
        }
    }

    /** SES overwrites Message-ID, so the link back is our own X-Kipsend-Id header, echoed in mail.headers. */
    private static function publicId(array $mail): ?string
    {
        foreach (self::list($mail['headers'] ?? null) as $h) {
            if (is_array($h) && is_string($h['name'] ?? null) && strcasecmp($h['name'], 'X-Kipsend-Id') === 0) {
                $pid = trim(self::str($h['value'] ?? null) ?? '');
                return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $pid) === 1 ? $pid : null;
            }
        }
        return null;
    }

    private static function dsn(mixed $status, string $fallback): string
    {
        return is_string($status) && \App\Mail\Bounce\Classifier::isDsn($status) ? $status : $fallback;
    }

    private static function ts(mixed $iso): string
    {
        $t = is_string($iso) ? strtotime($iso) : false;
        return gmdate('Y-m-d H:i:s', $t === false ? time() : $t);
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) ? $v : null;
    }

    /** @return array<mixed> */
    private static function arr(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }

    /** First MAX_RECIPIENTS items of a JSON list; anything else is empty. @return array<mixed> */
    private static function list(mixed $v): array
    {
        return is_array($v) ? array_slice($v, 0, self::MAX_RECIPIENTS) : [];
    }

    private static function addr(mixed $v): string
    {
        return is_string($v) ? strtolower(trim($v)) : '';
    }
}
