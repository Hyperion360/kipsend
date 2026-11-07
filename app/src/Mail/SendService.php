<?php // app/src/Mail/SendService.php
namespace App\Mail;
use Kip\Database;

/**
 * The send path: validate, enforce the key's scope and daily limit, skip
 * suppressed addresses, record one row per recipient, then hand each message to
 * Postfix. Recording happens in one transaction before any delivery.
 */
final class SendService
{
    private const MAX_RECIPIENTS = 50;

    public function __construct(private Database $db, private Suppressions $suppressions, private Sendmail $sendmail) {}

    /**
     * @param array<string,mixed> $key the authenticated api_keys row
     * @param array<string,mixed> $in  the decoded request body
     * @return array{messages: list<array{id:string,to:string,status:string,reason?:string}>}
     */
    public function send(array $key, array $in): array
    {
        [$fromName, $fromEmail] = self::parseFrom($in['from'] ?? null);
        $domainName = substr($fromEmail, strrpos($fromEmail, '@') + 1);
        $domain = $this->db->one('SELECT * FROM domains WHERE name = ?', [$domainName]);
        if ($domain === null || $domain['status'] !== 'active') {
            throw new ApiError(422, 'unknown_domain', "The domain '$domainName' is not set up for sending.");
        }
        if ($key['domain_id'] !== null && (int) $key['domain_id'] !== (int) $domain['id']) {
            throw new ApiError(403, 'domain_not_allowed', 'This API key cannot send for that domain.');
        }

        $recipients = self::recipients($in['to'] ?? null);
        $subject = $in['subject'] ?? null;
        if (!is_string($subject) || trim($subject) === '' || strlen($subject) > 900) {
            throw new ApiError(422, 'invalid_subject', 'A subject of 1 to 900 characters is required.');
        }
        $text = self::optString($in, 'text');
        $html = self::optString($in, 'html');
        if ($text === null && $html === null) throw new ApiError(422, 'missing_body', "Provide 'text', 'html', or both.");
        $replyTo = self::optString($in, 'reply_to');
        if ($replyTo !== null && !self::validEmail($replyTo)) throw new ApiError(422, 'invalid_reply_to', 'reply_to must be an email address.');
        $extra = $in['headers'] ?? [];
        if (!is_array($extra)) throw new ApiError(422, 'invalid_headers', "'headers' must be an object.");
        foreach ($extra as $k => $v) {
            if (!is_string($k) || !is_string($v)) throw new ApiError(422, 'invalid_headers', "'headers' must map names to strings.");
        }

        $used = (int) ($this->db->one(
            "SELECT COUNT(*) AS n FROM messages WHERE api_key_id = ? AND created_at >= ? AND status != 'suppressed'",
            [$key['id'], gmdate('Y-m-d 00:00:00')]
        )['n'] ?? 0);
        $suppressed = $this->suppressions->among($recipients);
        $sendable = count($recipients) - count($suppressed);
        if ($used + $sendable > (int) $key['daily_limit']) {
            throw new ApiError(429, 'daily_limit', 'This API key has reached its daily sending limit.');
        }

        $now = time();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $queued = [];
        $out = [];
        $this->db->begin();
        try {
            foreach ($recipients as $to) {
                $pid = 'msg_' . bin2hex(random_bytes(12));
                $status = isset($suppressed[$to]) ? 'suppressed' : 'queued';
                $raw = '';
                if ($status === 'queued') {
                    $raw = MessageBuilder::build([
                        'from_email' => $fromEmail, 'from_name' => $fromName, 'to' => $to, 'subject' => $subject,
                        'text' => $text, 'html' => $html, 'reply_to' => $replyTo, 'headers' => $extra,
                        'message_id' => $pid . '@' . $domainName, 'date' => $now,
                    ]);
                    $queued[$pid] = [$to, $raw, 'bounce+' . $pid . '@' . $domain['bounce_domain']];
                }
                $this->db->query(
                    'INSERT INTO messages (public_id, domain_id, api_key_id, message_id, from_email, to_email, subject, status, detail, size, created_at, updated_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$pid, $domain['id'], $key['id'], $pid . '@' . $domainName, $fromEmail, $to, substr($subject, 0, 255),
                     $status, $status === 'suppressed' ? $suppressed[$to] : null, strlen($raw), $stamp, $stamp]
                );
                $row = ['id' => $pid, 'to' => $to, 'status' => $status];
                if ($status === 'suppressed') $row['reason'] = $suppressed[$to];
                $out[$pid] = $row;
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        foreach ($queued as $pid => [$to, $raw, $envelope]) {
            try {
                $this->sendmail->deliver($envelope, [$to], $raw);
            } catch (\Throwable $e) {
                $detail = substr($e->getMessage(), 0, 300);
                $this->db->query("UPDATE messages SET status = 'failed', detail = ?, updated_at = ? WHERE public_id = ?", [$detail, gmdate('Y-m-d H:i:s'), $pid]);
                $out[$pid]['status'] = 'failed';
            }
        }
        if (count($recipients) === 1 && array_values($out)[0]['status'] === 'suppressed') {
            throw new ApiError(422, 'recipient_suppressed', 'That address is on the suppression list: ' . array_values($out)[0]['reason']);
        }
        return ['messages' => array_values($out)];
    }

    public static function validEmail(string $e): bool
    {
        return strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array{0:?string,1:string} */
    private static function parseFrom(mixed $from): array
    {
        if (is_array($from)) {
            $email = $from['email'] ?? null;
            $name = $from['name'] ?? null;
        } elseif (is_string($from) && preg_match('/^\s*(.*?)\s*<([^<>]+)>\s*$/', $from, $m) === 1) {
            $email = $m[2];
            $name = trim($m[1], " \"") ?: null;
        } else {
            $email = $from;
            $name = null;
        }
        if (!is_string($email) || !self::validEmail($email)) throw new ApiError(422, 'invalid_from', "'from' must be an email address, optionally with a name.");
        if ($name !== null && !is_string($name)) throw new ApiError(422, 'invalid_from', 'The sender name must be a string.');
        return [$name, strtolower($email)];
    }

    /** @return list<string> */
    private static function recipients(mixed $to): array
    {
        $list = is_string($to) ? [$to] : $to;
        if (!is_array($list) || $list === []) throw new ApiError(422, 'invalid_to', "'to' must be an email address or a list of them.");
        if (count($list) > self::MAX_RECIPIENTS) throw new ApiError(422, 'too_many_recipients', 'At most ' . self::MAX_RECIPIENTS . ' recipients per request.');
        $out = [];
        foreach ($list as $e) {
            if (!is_string($e) || !self::validEmail($e)) throw new ApiError(422, 'invalid_to', 'Every recipient must be a valid email address.');
            $out[strtolower($e)] = true;
        }
        return array_keys($out);
    }

    /** @param array<string,mixed> $in */
    private static function optString(array $in, string $k): ?string
    {
        if (!isset($in[$k])) return null;
        if (!is_string($in[$k])) throw new ApiError(422, 'invalid_' . $k, "'$k' must be a string.");
        return $in[$k] === '' ? null : $in[$k];
    }
}
