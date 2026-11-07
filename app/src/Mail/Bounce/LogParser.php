<?php // app/src/Mail/Bounce/LogParser.php
namespace App\Mail\Bounce;

/**
 * Turns one Postfix mail.log line into zero or more events. Pure: no database,
 * no clock except the optional "now" used to guess the year of classic syslog
 * timestamps. A line that is not about our mail returns an empty list, and a
 * malformed line never throws.
 *
 * Event shapes (ts is UTC, "Y-m-d H:i:s"):
 *   link    {type, qid, public_id, ts, via: 'from'|'message-id'}
 *   outcome {type, qid, kind: sent|deferred|bounced|expired, to, orig_to, dsn, reply, relay, ts, public_id}
 *   notice  {type, qid, ts}   the bounce daemon mailed a failure notice
 */
final class LogParser
{
    private const PREFIX = '/^(?<ts>\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?|[A-Z][a-z]{2}\s+\d{1,2}\s+\d{2}:\d{2}:\d{2})\s+\S+\s+postfix[\w.-]*\/(?<proc>[\w-]+)(?:\[\d+\])?:\s+(?<qid>[0-9A-Za-z]{5,20}):\s+(?<msg>.+)$/';
    private const TOKEN = 'msg_[0-9a-f]{24}';
    private const REPLY_MAX = 512;

    private \DateTimeZone $tz;

    /** @param string $tz zone of classic syslog timestamps, which carry none */
    public function __construct(private ?int $now = null, string $tz = 'UTC')
    {
        $this->tz = new \DateTimeZone($tz);
    }

    /** @return list<array<string,mixed>> */
    public function parse(string $line): array
    {
        $line = rtrim($line, "\r\n");
        if (strlen($line) > 8192 || preg_match(self::PREFIX, $line, $m) !== 1) return [];
        $qid = $m['qid'];
        $msg = $m['msg'];

        if (str_starts_with($msg, 'from=<')) return $this->fromLine($qid, $msg, $m['ts']);
        if (str_starts_with($msg, 'message-id=<')) {
            if (preg_match('/^message-id=<(' . self::TOKEN . ')@/i', $msg, $t) !== 1) return [];
            $ts = $this->timestamp($m['ts']);
            return $ts === null ? [] : [['type' => 'link', 'qid' => $qid, 'public_id' => strtolower($t[1]), 'ts' => $ts, 'via' => 'message-id']];
        }
        if (str_starts_with($msg, 'to=<')) return $this->deliveryLine($qid, $msg, $m['ts']);
        if (str_starts_with($msg, 'sender non-delivery notification:') && $m['proc'] === 'bounce') {
            $ts = $this->timestamp($m['ts']);
            return $ts === null ? [] : [['type' => 'notice', 'qid' => $qid, 'ts' => $ts]];
        }
        return [];
    }

    /** @return list<array<string,mixed>> */
    private function fromLine(string $qid, string $msg, string $rawTs): array
    {
        if (preg_match('/^from=<(?<from>[^>]*)>,\s+(?:size=\d+,\s+nrcpt=\d+|status=(?<status>expired))/', $msg, $m) !== 1) return [];
        if (preg_match('/^bounce\+(' . self::TOKEN . ')@/i', $m['from'], $t) !== 1) return [];
        $ts = $this->timestamp($rawTs);
        if ($ts === null) return [];
        $id = strtolower($t[1]);
        $events = [['type' => 'link', 'qid' => $qid, 'public_id' => $id, 'ts' => $ts, 'via' => 'from']];
        if (($m['status'] ?? '') === 'expired') {
            // Postfix gave up and is returning the message to the sender.
            $events[] = ['type' => 'outcome', 'qid' => $qid, 'kind' => 'expired', 'to' => null, 'orig_to' => null, 'dsn' => '4.4.7',
                'reply' => 'delivery time expired, returned to sender', 'relay' => null, 'ts' => $ts, 'public_id' => $id];
        }
        return $events;
    }

    /** @return list<array<string,mixed>> */
    private function deliveryLine(string $qid, string $msg, string $rawTs): array
    {
        $re = '/^to=<(?<to>[^>]*)>,\s+(?:orig_to=<(?<orig>[^>]*)>,\s+)?relay=(?<relay>[^,]+),\s+(?:conn_use=\d+,\s+)?delay=[\d.]+,\s+delays=[\d.\/]+,\s+(?:dsn=(?<dsn>\d\.\d{1,3}\.\d{1,3}),\s+)?status=(?<status>sent|deferred|bounced|expired)(?:\s+\((?<reply>.*)\))?\s*$/s';
        if (preg_match($re, $msg, $m) !== 1) return [];
        $ts = $this->timestamp($rawTs);
        if ($ts === null) return [];
        $relay = null;
        if (preg_match('/^([^\[:\s]+)/', $m['relay'], $r) === 1 && $r[1] !== 'none') $relay = $r[1];
        $reply = isset($m['reply']) && $m['reply'] !== '' ? mb_strcut($m['reply'], 0, self::REPLY_MAX, 'UTF-8') : null;
        return [[
            'type' => 'outcome', 'qid' => $qid, 'kind' => $m['status'],
            'to' => strtolower($m['to']), 'orig_to' => isset($m['orig']) && $m['orig'] !== '' ? strtolower($m['orig']) : null,
            'dsn' => ($m['dsn'] ?? '') !== '' ? $m['dsn'] : null, 'reply' => $reply, 'relay' => $relay, 'ts' => $ts, 'public_id' => null,
        ]];
    }

    /** UTC "Y-m-d H:i:s" for an ISO 8601 or classic syslog stamp, or null when unreadable. */
    private function timestamp(string $raw): ?string
    {
        try {
            if (isset($raw[4]) && $raw[4] === '-') {
                return (new \DateTimeImmutable($raw, $this->tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
            $now = $this->now ?? time();
            $norm = preg_replace('/\s+/', ' ', $raw);
            $year = (int) gmdate('Y', $now);
            // Syslog stamps have no year. Try this year, then last year when the date does not exist
            // (Feb 29 in a non-leap year) or lands well ahead of now.
            foreach ([$year, $year - 1] as $y) {
                $d = $this->inYear($norm, $y);
                if ($d !== null && $d->getTimestamp() <= $now + 86400) return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** The stamp read as a local time in $year, or null when that date or time does not exist. */
    private function inYear(string $norm, int $year): ?\DateTimeImmutable
    {
        // createFromFormat rolls "Nov 99" over instead of failing, so require a round trip.
        // Checked in UTC: in a local zone the round trip fails for a time inside the spring-forward gap,
        // and that real event would be dropped.
        $check = \DateTimeImmutable::createFromFormat('M j H:i:s Y', $norm . ' ' . $year, new \DateTimeZone('UTC'));
        if ($check === false || $check->format('M j H:i:s') !== $norm) return null;
        $d = \DateTimeImmutable::createFromFormat('M j H:i:s Y', $norm . ' ' . $year, $this->tz);
        return $d === false ? null : $d;
    }
}
