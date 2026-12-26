<?php // app/src/Mail/Bounce/DsnIngest.php
namespace App\Mail\Bounce;
use Kip\Database;

/**
 * Reads one mail delivered to a bounce+<id>@ address: either a delivery
 * status notification (a late bounce, sent after the receiving server first
 * accepted the message) or an abuse report in ARF format.
 *
 * Trust rule for bounces: the recipient token must name a message we sent AND
 * the failed recipient inside the report must be that message's recipient.
 * Without the second check anyone could mail a fake bounce naming a victim.
 * Content problems never raise: handle() returns a reason string and the
 * caller exits 0, so Postfix never bounces our own bounces.
 */
final class DsnIngest
{
    private const TOKEN = 'msg_[0-9a-f]{24}';
    /** The largest inbound message the pipe works with; DMARC reports share it. */
    public const MAX_BYTES = 5_000_000;

    public function __construct(private Database $db, private LogProcessor $processor) {}

    /** @return string "recorded" or "ignored: why" */
    public function handle(string $raw, string $envelopeRecipient): string
    {
        // Cut, not refused: a bounce that returns a large original still has its report up front,
        // and refusing it would leave the address unsuppressed. (DMARC reports need the whole message.)
        if (strlen($raw) > self::MAX_BYTES) $raw = substr($raw, 0, self::MAX_BYTES);
        $msg = Mime::parse($raw);
        $ct = Mime::contentType(Mime::first($msg['headers'], 'content-type'));
        if ($ct['type'] !== 'multipart/report') return 'ignored: not a report';
        $leaves = Mime::leaves($msg);
        return match (strtolower($ct['params']['report-type'] ?? '')) {
            'delivery-status' => $this->bounce($msg, $leaves, $envelopeRecipient),
            'feedback-report' => $this->complaint($msg, $leaves, $envelopeRecipient),
            default => 'ignored: unknown report type',
        };
    }

    /** @param list<array{type:string,params:array<string,string>,headers:array<string,list<string>>,body:string}> $leaves */
    private function bounce(array $msg, array $leaves, string $envelopeRecipient): string
    {
        if (preg_match('/bounce\+(' . self::TOKEN . ')@/i', $envelopeRecipient, $t) !== 1) return 'ignored: no bounce token';
        $row = $this->db->one('SELECT id, public_id, to_email FROM messages WHERE public_id = ?', [strtolower($t[1])]);
        if ($row === null) return 'ignored: unknown message';

        $status = null;
        foreach ($leaves as $leaf) {
            if ($leaf['type'] === 'message/delivery-status') $status = $leaf['body'];
        }
        // An auto-reply or out-of-office has no delivery-status part at all.
        if ($status === null) return 'ignored: no delivery status';

        $groups = preg_split('/\n{2,}/', trim($status)) ?: [];
        $mta = Mime::headers($groups[0] ?? '');
        foreach (array_slice($groups, 1) as $g) {
            $f = Mime::headers($g);
            $final = self::address(Mime::first($f, 'final-recipient'));
            if ($final === null || $final !== strtolower($row['to_email'])) continue;
            if (strtolower(Mime::first($f, 'action') ?? '') !== 'failed') return 'ignored: not a failure';
            $dsn = trim((string) Mime::first($f, 'status'));
            if (!Classifier::isDsn($dsn)) return 'ignored: no status code';
            $reply = self::stripTypePrefix((string) Mime::first($f, 'diagnostic-code'));
            $reply = $reply === '' || $reply === null ? null : mb_strcut($reply, 0, 512, 'UTF-8');
            $relay = self::stripTypePrefix((string) Mime::first($mta, 'reporting-mta'));
            $this->processor->process([[
                'type' => 'outcome', 'qid' => 'dsn-' . self::fingerprint($msg, $leaves), 'kind' => 'bounced', 'to' => null, 'orig_to' => null,
                'dsn' => $dsn, 'reply' => $reply, 'relay' => $relay === '' ? null : $relay,
                'ts' => self::when(Mime::first($msg['headers'], 'date')), 'public_id' => $row['public_id'], 'late' => true,
            ]]);
            return 'recorded';
        }
        return 'ignored: recipient does not match the message';
    }

    /** @param list<array{type:string,params:array<string,string>,headers:array<string,list<string>>,body:string}> $leaves */
    private function complaint(array $msg, array $leaves, string $envelopeRecipient): string
    {
        $report = null;
        $returned = '';
        foreach ($leaves as $leaf) {
            if ($leaf['type'] === 'message/feedback-report') $report = Mime::headers($leaf['body']);
            if ($leaf['type'] === 'message/rfc822' || $leaf['type'] === 'text/rfc822-headers') $returned .= $leaf['body'] . "\n";
        }
        if ($report === null) return 'ignored: no feedback report';
        if (strtolower(Mime::first($report, 'feedback-type') ?? '') !== 'abuse') return 'ignored: not an abuse report';

        // Our own Message-ID first, then the VERP token wherever it shows up.
        $pid = null;
        if (preg_match('/^message-id:\s*<(' . self::TOKEN . ')@/im', $returned, $m) === 1
            || preg_match('/bounce\+(' . self::TOKEN . ')@/i', $returned . ' ' . $envelopeRecipient, $m) === 1) {
            $pid = strtolower($m[1]);
        }
        if ($pid === null) return 'ignored: cannot match a message';
        $row = $this->db->one('SELECT id, to_email FROM messages WHERE public_id = ?', [$pid]);
        if ($row === null) return 'ignored: unknown message';

        // Some providers redact the recipient. When it is given it must be ours.
        $given = self::address(Mime::first($report, 'original-rcpt-to'));
        if ($given !== null && $given !== strtolower($row['to_email'])) return 'ignored: recipient does not match the message';

        $when = Mime::first($report, 'arrival-date') ?? Mime::first($msg['headers'], 'date');
        $this->processor->process([[
            'type' => 'complaint', 'qid' => 'arf-' . self::fingerprint($msg, $leaves), 'public_id' => $pid,
            'ts' => self::when($when), 'reply' => 'abuse report',
        ]]);
        return 'recorded';
    }

    /** Drops a leading "type; " such as "rfc822; " or "smtp; " from a DSN field. */
    private static function stripTypePrefix(string $v): string
    {
        return preg_replace('/^\s*[\w-]+;\s*/', '', $v) ?? $v;
    }

    /** "rfc822; User@Example.com" or "<user@example.com>" to lowercase user@example.com. */
    private static function address(?string $v): ?string
    {
        if ($v === null) return null;
        $v = self::stripTypePrefix($v);
        $v = strtolower(trim($v, " \t<>"));
        return $v === '' ? null : $v;
    }

    private static function when(?string $header): string
    {
        // Only the start: strtotime takes many seconds on a long run of signs, and anyone can send one.
        $t = $header !== null ? strtotime(substr($header, 0, 200)) : false;
        return gmdate('Y-m-d H:i:s', $t === false ? time() : $t);
    }

    /** A stable id for this report, so delivering the same report twice records it once. */
    private static function fingerprint(array $msg, array $leaves): string
    {
        $id = Mime::first($msg['headers'], 'message-id');
        if ($id === null) $id = implode("\n", array_column($leaves, 'body'));
        return substr(sha1($id), 0, 16);
    }
}
