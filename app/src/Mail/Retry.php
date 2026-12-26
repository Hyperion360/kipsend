<?php // app/src/Mail/Retry.php
namespace App\Mail;
use App\Ops\WarmUp;
use Kip\Database;

/**
 * Hands the stored copy of a failed message back to Postfix for the same
 * recipient. It goes through the same gates as a fresh send (suppression,
 * paused domain or key, inactive domain, warm-up cap), because a retry is a new
 * delivery attempt, not a way around the rules. The Message-ID is unchanged, so
 * the log tailer links the new Postfix queue id to the same message.
 * In acs mode there is nothing to hand to: Azure owns the send path, so a retry
 * is refused before any handoff.
 */
final class Retry
{
    public const ACS_RETRY_BLOCKER = 'This install sends through Azure Communication Services, so failed messages cannot be retried. Send a new message.';

    public function __construct(private Database $db, private Suppressions $suppressions, private Sendmail $sendmail,
        private \App\Provider\ProviderConfig $provider = new \App\Provider\ProviderConfig(),
        private int $warmupStart = WarmUp::DEFAULT_START) {}

    /**
     * Why this message cannot be retried, or null when it can. Pure on the rows
     * the message screen already holds, so the button and the action agree.
     *
     * @param array<string,mixed> $m message row (status, detail, has_raw)
     * @param list<array<string,mixed>> $events its delivery events
     */
    public static function blocker(array $m, array $events): ?string
    {
        $status = (string) $m['status'];
        if (!in_array($status, ['failed', 'expired', 'bounced'], true)) return 'Only failed, expired or policy-bounced messages can be retried.';
        if (($m['detail'] ?? '') === 'recipient_domain_invalid') return 'The recipient domain cannot receive mail, so a retry would fail again.';
        if ($status === 'bounced') {
            // A bounce that blames the address (hard, not about our reputation) is final; policy and temporary ones may clear.
            $policy = false;
            foreach ($events as $e) {
                if ($e['kind'] === 'bounced' && ((int) $e['reputation'] === 1 || $e['type'] === 'soft')) $policy = true;
            }
            if (!$policy) return 'The recipient server rejected the address. Retrying would only repeat the bounce.';
        }
        if (empty($m['has_raw'])) return 'The stored copy of this message is gone (too large, or older than the retention period).';
        return null;
    }

    /** @return array{ok:bool,message:string} */
    public function retry(string $publicId): array
    {
        // This server holds no sending DKIM or SPF identity in acs mode: handing the stored
        // copy to local Postfix would send unsigned, unreported mail straight from the server IP.
        if ($this->provider->name === 'acs') return self::no(self::ACS_RETRY_BLOCKER);
        $m = $this->db->one(
            'SELECT m.*, (m.raw_message IS NOT NULL) AS has_raw, d.status AS domain_status, d.paused_at AS domain_paused, d.bounce_domain,
                    k.revoked_at AS key_revoked, k.paused_at AS key_paused
               FROM messages m JOIN domains d ON d.id = m.domain_id LEFT JOIN api_keys k ON k.id = m.api_key_id
              WHERE m.public_id = ?',
            [$publicId]
        );
        if ($m === null) return self::no('That message does not exist.');
        $events = $this->db->all('SELECT kind, type, reputation FROM message_events WHERE message_id = ?', [$m['id']]);
        $why = self::blocker($m, $events);
        if ($why !== null) return self::no($why);

        $to = (string) $m['to_email'];
        if ($this->suppressions->among([$to]) !== []) return self::no('That address is on the suppression list, so nothing was sent.');
        if ($m['domain_status'] !== 'active') return self::no('The sending domain is not active.');
        if ($m['domain_paused'] !== null) return self::no('Sending for this domain is paused. Resume it on the Settings screen first.');
        if ($m['key_revoked'] !== null) return self::no('The API key that sent this message has been revoked.');
        if ($m['key_paused'] !== null) return self::no('Sending for the API key that sent this message is paused. Resume it on the Settings screen first.');
        $cap = WarmUp::currentCap($this->db, $this->warmupStart);
        if ($cap !== null && WarmUp::sentToday($this->db, time()) + 1 > $cap) return self::no("The warm-up limit of $cap messages for today is used up. Try again tomorrow.");

        $now = time();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        // Turning today's failed message back to 'queued' already puts it in today's count.
        $extra = $m['status'] !== 'failed' || $m['created_at'] < gmdate('Y-m-d 00:00:00', $now);
        \App\Support\Tx::beginWrite($this->db);
        try {
            // The warm-up cap again, now that sends racing us have committed.
            if ($cap !== null && WarmUp::sentToday($this->db, $now) + 1 > $cap) {
                $this->db->rollBack();
                return self::no("The warm-up limit of $cap messages for today is used up. Try again tomorrow.");
            }
            // Only the retry that still finds the status it checked may proceed: a competing retry
            // that got here first has already queued the message, and sending twice is the failure.
            $won = $this->db->query("UPDATE messages SET status = 'queued', detail = NULL, updated_at = ? WHERE id = ? AND status = ?", [$stamp, $m['id'], $m['status']]);
            if ($won->rowCount() === 0) {
                $this->db->rollBack();
                return self::no('That message is no longer in a state that can be retried.');
            }
            if ($extra) WarmUp::countRetry($this->db, $now);
            // A placeholder queue id: it keeps the timeline honest and the unique key happy until the tailer learns the real one.
            $this->db->query(
                "INSERT INTO message_events (message_id, queue_id, recipient, kind, type, event_at, created_at) VALUES (?,?,?,'queued','none',?,?)",
                [$m['id'], 'retry-' . $now . '-' . bin2hex(random_bytes(3)), $to, $stamp, $stamp]
            );
            $this->db->commit();
        } catch (\Throwable $t) {
            $this->db->rollBack();
            throw $t;
        }
        try {
            $this->sendmail->deliver('bounce+' . $m['public_id'] . '@' . $m['bounce_domain'], [$to], (string) $m['raw_message']);
        } catch (\Throwable $e) {
            $this->db->query("UPDATE messages SET status = 'failed', detail = ?, updated_at = ? WHERE id = ?", [mb_strcut(mb_scrub($e->getMessage(), 'UTF-8'), 0, 300, 'UTF-8'), $stamp, $m['id']]);
            // Give the slot back only for an older message. One created today has just dropped out of
            // the count as 'failed', and the slot stands for the send that did leave earlier.
            if ($m['created_at'] < gmdate('Y-m-d 00:00:00', $now)) WarmUp::countRetry($this->db, $now, -1);
            return self::no('The mail server did not accept the message: ' . mb_strcut(mb_scrub($e->getMessage(), 'UTF-8'), 0, 200, 'UTF-8'));
        }
        return ['ok' => true, 'message' => 'The message was handed back to the mail server. Its timeline updates when delivery is reported.'];
    }

    /** @return array{ok:bool,message:string} */
    private static function no(string $why): array { return ['ok' => false, 'message' => $why]; }
}
