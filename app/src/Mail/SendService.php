<?php // app/src/Mail/SendService.php
namespace App\Mail;
use App\Mail\Content\{ContentScore, ContentScorer, NullScorer};
use App\Ops\WarmUp;
use App\Webhooks\Emitter;
use Kip\Database;

/**
 * The send path: validate, enforce the key's scope and daily limit, skip
 * suppressed addresses, record one row per recipient, then hand each message to
 * Postfix. Recording happens in one transaction before any delivery.
 */
final class SendService
{
    /** Seconds a client should wait before polling again after a paused key or domain; a suggested interval, not a promise the pause will have lifted (only an operator lifts it). */
    public const PAUSED_RETRY_AFTER = 900;
    private const MAX_RECIPIENTS = 50;
    private const MIN_ROW_CEILING = 1000;
    private const ROW_CEILING_FACTOR = 5;
    /** Bytes of text and html together. Every recipient's copy is built and held before the first handoff. */
    private const MAX_BODY_BYTES = 2 * 1024 * 1024;
    /** Bytes of a sender name. Every copy carries it, and at this length the From line stays under 998 bytes. */
    private const MAX_NAME_BYTES = 200;
    /** A longer `from` string is never parsed: the pattern slows with the square of a long run of spaces. */
    private const MAX_FROM_BYTES = 1000;
    private ContentScorer $scorer;
    /** The one way a finished message leaves: the relay transport when one is given, local sendmail otherwise. */
    private Transport $transport;
    private \Closure $warn;
    private bool $handoffStarted = false;
    /** Largest message kept for a later retry; a bigger one is sent normally but cannot be retried. */
    public const RAW_KEEP_BYTES = 262144;

    public function __construct(
        private Database $db,
        private Suppressions $suppressions,
        private Sendmail $sendmail,
        private RecipientDomains $recipientDomains,
        private int $recipientHourlyCap = 5,
        private ?UnsubscribeTokens $unsubscribeTokens = null,
        private ?Emitter $events = null,
        // Typed loosely on purpose: the container cannot autowire an interface, and a builtin type falls back to null.
        ?object $scorer = null,
        ?callable $warn = null,
        private \App\Provider\ProviderConfig $provider = new \App\Provider\ProviderConfig(),
        // Same looseness for the relay transport (DELTA from the plan's "type the
        // parameter Transport"): an interface-typed parameter would make the container
        // try to instantiate the interface, which breaks autowired boots that bind
        // Sendmail::class (SendTest and the prod default). Null keeps local sendmail.
        ?object $relayTransport = null,
        // The queue_links writer: it is what bumps daily_stats.sent for link events.
        private ?\App\Mail\Bounce\LogProcessor $processor = null,
        // Attachments are refused unless the operator turned them on.
        private bool $attachments = false,
        private int $warmupStart = WarmUp::DEFAULT_START,
    ) {
        if ($scorer !== null && !$scorer instanceof ContentScorer) throw new \InvalidArgumentException('The scorer must implement ' . ContentScorer::class . '.');
        if ($relayTransport !== null && !$relayTransport instanceof Transport) throw new \InvalidArgumentException('The relay transport must implement ' . Transport::class . '.');
        $this->scorer = $scorer ?? new NullScorer();
        $this->events ??= new Emitter($db);
        $this->warn = $warn !== null ? \Closure::fromCallable($warn) : static function (string $m): void { error_log($m); };
        $this->transport = $relayTransport instanceof Transport ? $relayTransport : $this->sendmail;
    }

    /** True once the last send() reached Postfix for any recipient; a failure after that point may have sent mail. */
    public function handoffStarted(): bool
    {
        return $this->handoffStarted;
    }

    private function assertUnderWarmupCap(int $adding): void
    {
        $cap = WarmUp::currentCap($this->db, $this->warmupStart);
        if ($cap !== null && $adding > 0 && WarmUp::sentToday($this->db, time()) + $adding > $cap) {
            throw new ApiError(429, 'warmup_limit', "The server is still warming up and has reached today's sending limit of $cap. Try again tomorrow.");
        }
    }

    /**
     * @param array<string,mixed> $key the authenticated api_keys row
     * @param array<string,mixed> $in  the decoded request body
     * @return array{messages: list<array{id:string,to:string,status:string,reason?:string}>, content?: array<string,mixed>, warnings?: list<array{code:string,message:string}>}
     */
    public function send(array $key, array $in): array
    {
        $this->handoffStarted = false;
        [$fromName, $fromEmail] = self::parseFrom($in['from'] ?? null);
        $domainName = substr($fromEmail, strrpos($fromEmail, '@') + 1);
        $domain = $this->db->one('SELECT * FROM domains WHERE name = ?', [$domainName]);
        if ($domain === null) {
            throw new ApiError(422, 'unknown_domain', "The domain '$domainName' is not set up for sending.");
        }
        if ($domain['status'] === 'pending') {
            throw new ApiError(422, 'domain_not_verified', "The domain '$domainName' is not verified yet. It cannot send until an operator activates it.");
        }
        if ($domain['status'] !== 'active') {
            throw new ApiError(422, 'unknown_domain', "The domain '$domainName' is not set up for sending.");
        }
        if ($key['domain_id'] !== null && (int) $key['domain_id'] !== (int) $domain['id']) {
            throw new ApiError(403, 'domain_not_allowed', 'This API key cannot send for that domain.');
        }

        // A tripped circuit breaker refuses new mail until an operator resumes it.
        if (($domain['paused_at'] ?? null) !== null) {
            throw new ApiError(503, 'sending_paused', "Sending for '$domainName' is paused: " . ($domain['paused_reason'] ?? 'an operator paused it.'), [], ['Retry-After' => (string) self::PAUSED_RETRY_AFTER]);
        }
        if (($key['paused_at'] ?? null) !== null) {
            throw new ApiError(503, 'sending_paused', 'Sending for this API key is paused: ' . ($key['paused_reason'] ?? 'an operator paused it.'), [], ['Retry-After' => (string) self::PAUSED_RETRY_AFTER]);
        }

        $recipients = self::recipients($in['to'] ?? null);
        $subject = $in['subject'] ?? null;
        if (!is_string($subject) || trim($subject) === '' || strlen($subject) > 900) {
            throw new ApiError(422, 'invalid_subject', 'A subject of 1 to 900 characters is required.');
        }
        $text = self::optString($in, 'text');
        $html = self::optString($in, 'html');
        if ($text === null && $html === null) throw new ApiError(422, 'missing_body', "Provide 'text', 'html', or both.");
        if (strlen($text ?? '') + strlen($html ?? '') > self::MAX_BODY_BYTES) {
            throw new ApiError(422, 'body_too_large', "'text' and 'html' together are limited to " . (self::MAX_BODY_BYTES >> 20) . ' MB.');
        }
        $replyTo = self::optString($in, 'reply_to');
        if ($replyTo !== null && !self::validEmail($replyTo)) throw new ApiError(422, 'invalid_reply_to', 'reply_to must be an email address.');
        $extra = $in['headers'] ?? [];
        if (!is_array($extra)) throw new ApiError(422, 'invalid_headers', "'headers' must be an object.");
        foreach ($extra as $k => $v) {
            if (!is_string($k) || !is_string($v)) throw new ApiError(422, 'invalid_headers', "'headers' must map names to strings.");
        }

        $unsubscribe = $in['unsubscribe'] ?? false;
        if (!is_bool($unsubscribe)) throw new ApiError(422, 'invalid_unsubscribe', "'unsubscribe' must be true or false.");
        // Refuse before anything is recorded, so a missing secret never leaves half a batch behind.
        if ($unsubscribe && ($this->unsubscribeTokens === null || !$this->unsubscribeTokens->ready())) {
            throw new ApiError(500, 'unsubscribe_unavailable', 'Unsubscribe links need KIPSEND_SECRET to be set on the server.');
        }

        $attachments = $this->attachments($in['attachments'] ?? null, count($recipients));

        // Scored once per request, before anything is recorded, so a block leaves no rows behind.
        $content = $this->scoreContent($key, $subject, $text, $html);

        $suppressed = $this->suppressions->among($recipients);
        $live = array_values(array_filter($recipients, fn($r) => !isset($suppressed[$r])));
        // Cheap refusals first: a key already at its limits must not cost the server any DNS lookups.
        // One more sendable address is assumed when anyone is live; the exact check follows the lookups.
        $this->assertUnderDailyLimit($key, $live === [] ? 0 : 1);
        $this->assertUnderRowCeiling($key, count($recipients));
        // Only addresses that could actually be sent to are looked up or counted.
        $verdicts = $this->recipientDomains->check(array_map(self::domainOf(...), $live));
        $invalid = array_flip(array_filter($live, fn($r) => $verdicts[self::domainOf($r)] === RecipientDomains::INVALID));
        $sendable = array_values(array_filter($live, fn($r) => !isset($invalid[$r])));

        $this->assertUnderDailyLimit($key, count($sendable));
        $this->assertUnderRowCeiling($key, count($recipients));
        // The warm-up cap is global: a new IP earns volume day by day. Null means switched off.
        $this->assertUnderWarmupCap(count($sendable));
        $this->enforceRecipientCap($sendable);

        $now = time();
        $stamp = gmdate('Y-m-d H:i:s', $now);
        $queued = [];
        $out = [];
        \App\Support\Tx::run($this->db, function () use ($key, $recipients, $sendable, $suppressed, $invalid, $unsubscribe, $domain, $domainName, $fromEmail, $fromName, $subject, $text, $html, $replyTo, $extra, $attachments, $now, $stamp, $content, &$queued, &$out) {
            // Checked again now that we hold the write lock: two requests that both passed the early
            // check cannot both fit under the limit.
            $this->assertUnderDailyLimit($key, count($sendable));
            $this->assertUnderRowCeiling($key, count($recipients));
            // And the global warm-up cap, with today's count read after the lock.
            $this->assertUnderWarmupCap(count($sendable));
            // Same for the per-address hourly cap: the early check is only a cheap refusal.
            $this->enforceRecipientCap($sendable);
            foreach ($recipients as $to) {
                $pid = MessageId::fromBytes(random_bytes(12));
                $status = isset($suppressed[$to]) ? 'suppressed' : (isset($invalid[$to]) ? 'failed' : 'queued');
                $detail = $status === 'suppressed' ? $suppressed[$to] : ($status === 'failed' ? 'recipient_domain_invalid' : null);
                $raw = '';
                if ($status === 'queued') {
                    $link = null;
                    if ($unsubscribe) {
                        $token = $this->unsubscribeTokens->sign($pid);
                        // Relayed mail has no bounce MX pointing here, so a mailto: address would go nowhere.
                        $link = ['url' => $this->unsubscribeTokens->url($token),
                            'mailto' => $this->provider->isRelay() ? null : 'unsubscribe+' . $token . '@' . $domain['bounce_domain']];
                    }
                    $input = [
                        'from_email' => $fromEmail, 'from_name' => $fromName, 'to' => $to, 'subject' => $subject,
                        'text' => $text, 'html' => $html, 'reply_to' => $replyTo, 'headers' => $extra,
                        'message_id' => $pid . '@' . $domainName, 'date' => $now,
                        'feedback_id' => MessageBuilder::feedbackId($key['id'], $domainName),
                        'extra' => $this->provider->name === 'ses'
                            ? ['X-SES-CONFIGURATION-SET' => $this->provider->configurationSet, 'X-Kipsend-Id' => $pid]
                            : ($this->provider->name === 'acs' ? ['X-Kipsend-Id' => $pid] : []),
                    ] + ($link !== null ? ['unsubscribe' => $link] : [])
                      + ($attachments !== [] ? ['attachments' => $attachments] : []);
                    $raw = MessageBuilder::build($input);
                    // Only the input is kept: holding every recipient's built message multiplies the memory by the batch.
                    $queued[$pid] = [$to, 'bounce+' . $pid . '@' . $domain['bounce_domain'], $input];
                }
                $this->db->query(
                    'INSERT INTO messages (public_id, domain_id, api_key_id, message_id, from_email, to_email, subject, status, detail, size, created_at, updated_at, raw_message, spam_score, spam_rating, spam_categories)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$pid, $domain['id'], $key['id'], $pid . '@' . $domainName, $fromEmail, $to, mb_strcut($subject, 0, 255, 'UTF-8'),
                     $status, $detail, strlen($raw), $stamp, $stamp, $raw !== '' && strlen($raw) <= self::RAW_KEEP_BYTES ? $raw : null,
                     $content?->score, $content?->rating, $content === null ? null : json_encode((object) $content->categories)]
                );
                if ($unsubscribe && $status === 'queued') (new UnsubscribeLinks($this->db))->remember($pid, (int) $domain['id'], $to, $stamp);
                // Receivers hear that we skipped this address, committed with the row that says so.
                if ($status === 'suppressed') $this->events->emit('message.suppressed', (int) $domain['id'], $pid, ['message_id' => $pid, 'to' => $to, 'reason' => $detail]);
                $row = ['id' => $pid, 'to' => $to, 'status' => $status];
                if ($detail !== null) $row['reason'] = $detail;
                $out[$pid] = $row;
            }
        });

        // In acs mode every message gets a caller-chosen operation id, and every id is linked
        // to its row through LogProcessor (whose link case also bumps daily_stats.sent) before
        // the first REST call. Links exist for the whole batch up front, so a crash mid-loop
        // still leaves every accepted message findable through its link.
        $opIds = [];
        $acceptedPids = [];
        if ($this->provider->name === 'acs') {
            $this->processor ??= new \App\Mail\Bounce\LogProcessor($this->db, $this->suppressions, null, true);
            $linkEvents = [];
            foreach (array_keys($queued) as $pid) {
                $opIds[$pid] = self::uuid();
                $linkEvents[] = ['type' => 'link', 'public_id' => $pid, 'qid' => $opIds[$pid], 'ts' => $stamp];
            }
            $this->processor->process($linkEvents);
        }

        // Last look before each handoff: one cheap read, no write lock held while sendmail runs (a lock
        // here would serialize every send on a process spawn). A suppression that lands in the few
        // milliseconds after this read can still send once; the Postfix suppression map is the backstop.
        // Costs one extra indexed query per recipient. Outcomes are recorded together afterward.
        $suppressedNow = [];
        $failed = [];
        foreach ($queued as $pid => [$to, $envelope, $input]) {
            $reason = $this->suppressions->among([$to])[$to] ?? null;
            if ($reason !== null) {
                $suppressedNow[$pid] = $reason;
                continue;
            }
            try {
                // The same bytes the row's size and raw_message were taken from.
                $raw = MessageBuilder::build($input);
                $this->handoffStarted = true;
                if ($this->provider->name === 'acs') {
                    $returned = $this->transport->deliver($envelope, [$to], $raw, ['input' => $input, 'operation_id' => $opIds[$pid]]);
                    $acceptedPids[$pid] = true;
                    if (is_string($returned) && $returned !== '' && $returned !== $opIds[$pid]) {
                        // The provider answered with its own id: link that too, so a report
                        // carrying it still finds the message.
                        $this->processor->process([['type' => 'link', 'public_id' => $pid, 'qid' => $returned, 'ts' => $stamp]]);
                    }
                } else {
                    $this->transport->deliver($envelope, [$to], $raw);
                }
            } catch (\Throwable $e) {
                $failed[$pid] = mb_strcut(mb_scrub($e->getMessage(), 'UTF-8'), 0, 300, 'UTF-8');
            }
            // Freed now, not when the next build replaces it, so two are never held at once.
            unset($raw);
        }
        if ($suppressedNow !== [] || $failed !== []) {
            \App\Support\Tx::run($this->db, function () use ($suppressedNow, $failed, $domain, &$out) {
                $at = gmdate('Y-m-d H:i:s');
                foreach ($suppressedNow as $pid => $reason) {
                    $this->db->query("UPDATE messages SET status = 'suppressed', detail = ?, updated_at = ? WHERE public_id = ?", [$reason, $at, $pid]);
                    $this->events->emit('message.suppressed', (int) $domain['id'], $pid, ['message_id' => $pid, 'to' => $out[$pid]['to'], 'reason' => $reason]);
                    $out[$pid]['status'] = 'suppressed';
                    $out[$pid]['reason'] = $reason;
                }
                foreach ($failed as $pid => $detail) {
                    $this->db->query("UPDATE messages SET status = 'failed', detail = ?, updated_at = ? WHERE public_id = ?", [$detail, $at, $pid]);
                    $out[$pid]['status'] = 'failed';
                }
            });
        }
        // In acs mode a 202 from the provider means the message is accepted, not queued:
        // the row and the API answer carry the same status. The guard keeps this write from
        // stomping an outcome that landed while the batch was still sending: a report for a
        // linked id is applied the moment it arrives, so a later recipient's slow call gives
        // it the whole rest of the loop to land. When it did, the row's real status wins.
        if ($acceptedPids !== []) {
            \App\Support\Tx::run($this->db, function () use ($acceptedPids, &$out) {
                $at = gmdate('Y-m-d H:i:s');
                foreach (array_keys($acceptedPids) as $pid) {
                    $fresh = $this->db->query(
                        "UPDATE messages SET status = 'accepted', updated_at = ? WHERE public_id = ? AND status = 'queued'",
                        [$at, $pid],
                    )->rowCount() === 1;
                    if ($fresh) {
                        $out[$pid]['status'] = 'accepted';
                    } else {
                        $out[$pid]['status'] = (string) ($this->db->one('SELECT status FROM messages WHERE public_id = ?', [$pid])['status'] ?? 'accepted');
                    }
                }
            });
        }
        if ($invalid !== [] && count($invalid) === count($recipients)) {
            throw new ApiError(422, 'recipient_domain_invalid', 'No recipient domain can receive mail (no MX or address records, or a null MX).');
        }
        if (count($recipients) === 1 && array_values($out)[0]['status'] === 'suppressed') {
            throw new ApiError(422, 'recipient_suppressed', 'That address is on the suppression list: ' . array_values($out)[0]['reason']);
        }
        $result = ['messages' => array_values($out)];
        // Only a key that opted in sees its score; 'off' keys get the same response as before.
        if ($content !== null && in_array($key['spam_policy'] ?? 'off', ['warn', 'block'], true)) {
            $result['content'] = $content->toArray();
            if ($content->rating === ContentScore::POOR) {
                $result['warnings'] = [['code' => 'content_poor', 'message' => 'This message reads like spam to common filters. Soften urgency, money and hype wording.']];
            }
        }
        return $result;
    }

    /**
     * The request's attachments, checked and decoded. Refused, never dropped, when they are turned off.
     *
     * @return list<array{filename:string,content_type:string,content:string}>
     */
    private function attachments(mixed $in, int $recipients): array
    {
        if ($in === null || $in === []) return [];
        if (!$this->attachments) throw new ApiError(422, 'attachments_disabled', 'Attachments are turned off on this server.');
        $parsed = Attachments::parse($in);
        $bytes = array_sum(array_map(static fn(array $a): int => strlen($a['content']), $parsed));
        if ($bytes * $recipients > Attachments::MAX_DELIVERED_BYTES) {
            throw new ApiError(422, 'attachments_too_large', 'The attachment size times the number of recipients is limited to ' . (Attachments::MAX_DELIVERED_BYTES >> 20) . ' MB.');
        }
        return $parsed;
    }

    private function assertUnderDailyLimit(array $key, int $adding): void
    {
        $used = (int) ($this->db->one(
            "SELECT COUNT(*) AS n FROM messages WHERE api_key_id = ? AND created_at >= ? AND status != 'suppressed' AND COALESCE(detail, '') != 'recipient_domain_invalid'",
            [$key['id'], gmdate('Y-m-d 00:00:00')]
        )['n'] ?? 0);
        if ($used + $adding > (int) $key['daily_limit']) {
            throw new ApiError(429, 'daily_limit', 'This API key has reached its daily sending limit.');
        }
    }

    /**
     * Suppressed and bad-domain rows are free under the daily limit, but each still costs a row (and
     * a webhook for suppressed ones). This ceiling counts every row the key wrote today, whatever its status.
     */
    private function assertUnderRowCeiling(array $key, int $adding): void
    {
        $used = (int) ($this->db->one('SELECT COUNT(*) AS n FROM messages WHERE api_key_id = ? AND created_at >= ?', [$key['id'], gmdate('Y-m-d 00:00:00')])['n'] ?? 0);
        if ($used + $adding > max(self::MIN_ROW_CEILING, self::ROW_CEILING_FACTOR * (int) $key['daily_limit'])) {
            throw new ApiError(429, 'abuse_limit', 'This API key has recorded too many messages today, counting skipped and refused addresses. Try again after 00:00 UTC.');
        }
    }

    /**
     * Scores the wording once. A failing scorer never stops a send. Under the 'block'
     * policy a score under the key's minimum is refused with the flagged phrases.
     */
    private function scoreContent(array $key, string $subject, ?string $text, ?string $html): ?ContentScore
    {
        try {
            $score = $this->scorer->score($subject, $text, $html);
        } catch (\Throwable $e) {
            // Class name only: the message could quote the text that was being scored.
            ($this->warn)('Kipsend content scorer failed (' . get_class($e) . '); the message was sent unscored.');
            return null;
        }
        if ($score !== null && ($key['spam_policy'] ?? 'off') === 'block' && $score->score < (int) ($key['spam_min_score'] ?? ApiKeys::DEFAULT_MIN_SCORE)) {
            throw new ApiError(422, 'content_flagged', 'The wording scores ' . $score->score . ' (' . $score->rating . '), under this key\'s minimum of ' . (int) $key['spam_min_score'] . '. Soften the flagged wording and try again.', $score->toArray() + ['min_score' => (int) $key['spam_min_score']]);
        }
        return $score;
    }

    /**
     * At most N messages per address per rolling hour, across all keys.
     * Suppressed rows and refused bad domains were never sent, so they do not count.
     *
     * @param list<string> $emails unique, lowercase
     */
    private function enforceRecipientCap(array $emails): void
    {
        if ($emails === []) return;
        $in = implode(',', array_fill(0, count($emails), '?'));
        $rows = $this->db->all(
            "SELECT to_email, COUNT(*) AS n FROM messages WHERE to_email IN ($in) AND created_at >= ? AND status != 'suppressed' AND COALESCE(detail, '') != 'recipient_domain_invalid' GROUP BY to_email",
            [...$emails, gmdate('Y-m-d H:i:s', time() - 3600)]
        );
        foreach ($rows as $r) {
            if ((int) $r['n'] + 1 > $this->recipientHourlyCap) {
                throw new ApiError(429, 'recipient_rate', 'Too many messages to ' . $r['to_email'] . ' in the last hour.');
            }
        }
    }

    private static function domainOf(string $email): string
    {
        return substr($email, strrpos($email, '@') + 1);
    }

    /** A random UUIDv4: the caller-chosen operation id ACS reports back on. */
    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20, 12));
    }

    public static function validEmail(string $e): bool
    {
        // Plain dot-atom addresses only. The built-in check also accepts quoted local parts and
        // [ip] domains; those are legal but would reach the envelope, headers and maps unquoted.
        return strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false
            && preg_match('/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/D', $e) === 1;
    }

    /** @return array{0:?string,1:string} */
    private static function parseFrom(mixed $from): array
    {
        if (is_array($from)) {
            $email = $from['email'] ?? null;
            $name = $from['name'] ?? null;
        } elseif (is_string($from) && strlen($from) <= self::MAX_FROM_BYTES && preg_match('/^\s*+(.*?)\s*<([^<>]+)>\s*$/', $from, $m) === 1) {
            $email = $m[2];
            $name = trim($m[1], " \"") ?: null;
        } else {
            $email = $from;
            $name = null;
        }
        if (!is_string($email) || !self::validEmail($email)) throw new ApiError(422, 'invalid_from', "'from' must be an email address, optionally with a name.");
        if ($name !== null && !is_string($name)) throw new ApiError(422, 'invalid_from', 'The sender name must be a string.');
        if (strlen($name ?? '') > self::MAX_NAME_BYTES) throw new ApiError(422, 'invalid_from', 'The sender name is limited to ' . self::MAX_NAME_BYTES . ' bytes.');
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
