<?php // app/src/Mail/Bounce/LogProcessor.php
namespace App\Mail\Bounce;
use App\Mail\Suppressions;
use App\Webhooks\Emitter;
use Kip\Database;

/**
 * Applies parsed events to the database. One batch is one transaction, and the
 * tailer's file offset is saved inside it, so a crash can never leave events
 * applied without the offset (or the reverse). Applying an event twice is
 * harmless: the unique key on message_events turns a repeat into a no-op and
 * skips every side effect (status, counters, suppression).
 */
final class LogProcessor
{
    /** Statuses a late deferral must not overwrite. */
    private const FINAL = ['delivered', 'bounced', 'expired'];
    private const SOFT_STREAK = 5;
    private const SOFT_DAYS = 3;
    private const SOFT_EXPIRY_DAYS = 30;

    private Emitter $events;

    public function __construct(private Database $db, private Suppressions $suppressions, ?Emitter $events = null, private bool $relayMode = false)
    {
        $this->events = $events ?? new Emitter($db);
    }

    /**
     * @param list<array<string,mixed>> $events from LogParser or DsnIngest
     * @param array{path:string,inode:int,offset:int}|null $offset saved with the batch
     * @return array{events:int,duplicates:int,unlinked:int,ignored:int,suppressed:int}
     */
    public function process(array $events, ?array $offset = null): array
    {
        $r = ['events' => 0, 'duplicates' => 0, 'unlinked' => 0, 'ignored' => 0, 'suppressed' => 0];
        \App\Support\Tx::run($this->db, function () use ($events, $offset, &$r) {
            [$msgs, $byPid, $byQid] = $this->preload($events);
            /** @var array<string, array<string,int>> $stats day|domain => counters */
            $stats = [];
            /** @var array<string,true> $soft addresses with a new soft failure */
            $soft = [];

            foreach ($events as $e) {
                // A remote server chooses these bytes, and they need not be UTF-8.
                foreach (['reply', 'relay'] as $k) if (isset($e[$k])) $e[$k] = mb_scrub($e[$k], 'UTF-8');
                switch ($e['type']) {
                    case 'link':
                        $id = $byPid[$e['public_id']] ?? null;
                        if ($id === null) { $r['unlinked']++; break; }
                        $new = $this->db->query('INSERT OR IGNORE INTO queue_links (queue_id, message_id, created_at) VALUES (?,?,?)', [$e['qid'], $id, $e['ts']])->rowCount();
                        $byQid[$e['qid']] ??= $id;
                        if ($new > 0) self::bump($stats, $e['ts'], (int) $msgs[$id]['domain_id'], 'sent');
                        break;
                    case 'outcome':
                        $id = isset($e['public_id']) ? ($byPid[$e['public_id']] ?? null) : ($byQid[$e['qid']] ?? null);
                        if ($id === null) { $r['unlinked']++; break; }
                        if (!self::forThisRecipient($e, $msgs[$id])) { $r['ignored']++; break; }
                        $this->outcome($e, $msgs[$id], $stats, $soft, $r);
                        break;
                    case 'complaint':
                        $id = $byPid[$e['public_id']] ?? null;
                        if ($id === null) { $r['unlinked']++; break; }
                        $this->complaint($e, $msgs[$id], $stats, $r);
                        break;
                    default:
                        $r['ignored']++;
                }
            }
            foreach (array_keys($soft) as $email) $this->checkSoftStreak($email, $r);
            $this->flushStats($stats);
            if ($offset !== null) {
                $this->db->query(
                    'INSERT INTO log_offsets (path, inode, offset, updated_at) VALUES (?,?,?,?)
                     ON CONFLICT(path) DO UPDATE SET inode = excluded.inode, offset = excluded.offset, updated_at = excluded.updated_at',
                    [$offset['path'], $offset['inode'], $offset['offset'], gmdate('Y-m-d H:i:s')]
                );
            }
        });
        return $r;
    }

    /**
     * Only the columns the batch uses are read: raw_message can be 256 KB a row.
     * Two reads for the whole batch: messages by public id, and queue links
     * learned in earlier batches.
     *
     * @param list<array<string,mixed>> $events
     * @return array{0: array<int,array<string,mixed>>, 1: array<string,int>, 2: array<string,int>} messages by id, then public id and queue id mapped to message ids
     */
    private function preload(array $events): array
    {
        $pids = [];
        $qids = [];
        foreach ($events as $e) {
            if (isset($e['public_id'])) $pids[$e['public_id']] = true;
            if ($e['type'] === 'outcome' && !isset($e['public_id'])) $qids[$e['qid']] = true;
        }
        $msgs = [];
        $byPid = [];
        $byQid = [];
        foreach (array_chunk(array_keys($qids), 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->all("SELECT q.queue_id AS qid, m.id, m.public_id, m.domain_id, m.to_email, m.status FROM queue_links q JOIN messages m ON m.id = q.message_id WHERE q.queue_id IN ($in)", $chunk) as $row) {
                $qid = $row['qid'];
                unset($row['qid']);
                $id = (int) $row['id'];
                $msgs[$id] = $row;
                $byQid[$qid] = $id;
                $byPid[$row['public_id']] = $id;
            }
        }
        $need = array_values(array_filter(array_keys($pids), fn($p) => !isset($byPid[$p])));
        foreach (array_chunk($need, 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->all("SELECT id, public_id, domain_id, to_email, status FROM messages WHERE public_id IN ($in)", $chunk) as $row) {
                $msgs[(int) $row['id']] = $row;
                $byPid[$row['public_id']] = (int) $row['id'];
            }
        }
        return [$msgs, $byPid, $byQid];
    }

    /** A queue entry can carry other recipients; only events for this message's address count. */
    private static function forThisRecipient(array $e, array $msg): bool
    {
        $to = $e['to'] ?? null;
        if ($to === null) return true;
        $mine = strtolower($msg['to_email']);
        return $to === $mine || ($e['orig_to'] ?? null) === $mine;
    }

    private function outcome(array $e, array &$msg, array &$stats, array &$soft, array &$r): void
    {
        $kind = $e['kind'];
        // Relay mode: Postfix's "sent" only means the provider took the message. The provider's own event decides delivery.
        if ($this->relayMode && $kind === 'sent' && !($e['provider'] ?? false)) $kind = 'accepted';
        if (($kind === 'bounced' || $kind === 'expired') && $this->failureRecorded((int) $msg['id'], $e)) { $r['duplicates']++; return; }
        $v = Classifier::classify($kind, $e['dsn'] ?? null, $e['reply'] ?? null);
        $email = strtolower($msg['to_email']);
        $new = $this->db->query(
            'INSERT OR IGNORE INTO message_events (message_id, queue_id, recipient, kind, dsn, smtp_reply, relay, type, reputation, event_at, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$msg['id'], $e['qid'], $email, $kind, $e['dsn'] ?? null, $e['reply'] ?? null, $e['relay'] ?? null,
             $v->type, $v->reputation ? 1 : 0, $e['ts'], gmdate('Y-m-d H:i:s')]
        )->rowCount();
        if ($new === 0) { $r['duplicates']++; return; }
        $r['events']++;
        // Written in this batch's transaction: the webhook event exists only if the outcome committed.
        $name = match ($kind) { 'sent' => 'delivered', 'deferred' => 'deferred', 'bounced' => 'bounced', 'expired' => 'expired', default => null };
        if ($name !== null) {
            $this->events->message("message.$name", $msg, [
                'dsn' => $e['dsn'] ?? null, 'smtp_reply' => $e['reply'] ?? null, 'type' => $v->type,
                'relay' => $e['relay'] ?? null, 'occurred_at' => $e['ts'],
            ]);
        }

        $late = (bool) ($e['late'] ?? false);
        if ($late || !in_array($msg['status'], self::FINAL, true)) {
            $detail = $e['reply'] ?? $e['dsn'] ?? null;
            $this->db->query('UPDATE messages SET status = ?, detail = ?, updated_at = ? WHERE id = ?', [$v->messageStatus, $detail, $e['ts'], $msg['id']]);
            $msg['status'] = $v->messageStatus;
        }
        $col = match ($kind) { 'sent' => 'delivered', 'deferred' => 'deferred', 'accepted' => null, default => 'bounced' };
        if ($col !== null) self::bump($stats, $e['ts'], (int) $msg['domain_id'], $col);
        if ($v->suppressNow) {
            $before = $this->suppressions->among([$email])[$email] ?? null;
            $this->suppressions->addPermanent($email, 'hard_bounce', 'bounce', $e['dsn'] ?? null, $e['reply'] ?? null);
            if ($before === null || $before === 'soft_bounce') $this->suppressionAdded($email, 'hard_bounce', 'bounce', (int) $msg['domain_id'], $e['reply'] ?? null);
            $r['suppressed']++;
        }
        // A delivery proves a soft suppression wrong; tell receivers only when a row really went away.
        if ($v->resetsStreak && $this->suppressions->removeIfReason($email, 'soft_bounce')) {
            $this->events->emit('suppression.removed', null, null, ['email' => $email, 'reason' => 'soft_bounce', 'source' => 'delivery']);
        }
        if ($v->countsSoft) $soft[$email] = true;
    }

    /**
     * Postfix logs a failed delivery and also mails a notice about it, so one
     * attempt arrives twice. A retry's 'queued' row starts the next attempt.
     * A log line older than that row belongs to the attempt before it.
     */
    private function failureRecorded(int $id, array $e): bool
    {
        $retry = $this->db->one("SELECT id, event_at FROM message_events WHERE message_id = ? AND kind = 'queued' ORDER BY id DESC LIMIT 1", [$id]);
        // Times are compared for log lines only: a notice can carry a remote server's clock.
        $older = $retry !== null && !($e['late'] ?? false) && $e['ts'] < $retry['event_at'];
        return $this->db->one(
            "SELECT 1 AS found FROM message_events WHERE message_id = ? AND kind IN ('bounced','expired') AND id " . ($older ? '<' : '>') . ' ? LIMIT 1',
            [$id, $retry['id'] ?? 0]
        ) !== null;
    }

    private function complaint(array $e, array $msg, array &$stats, array &$r): void
    {
        $email = strtolower($msg['to_email']);
        // One recipient, one complaint. A report replayed under a new Message-ID gets a new queue_id,
        // so the unique index alone would count it every time.
        if ($this->db->one("SELECT 1 FROM message_events WHERE message_id = ? AND kind = 'complaint'", [$msg['id']]) !== null) {
            $r['duplicates']++;
            return;
        }
        $new = $this->db->query(
            'INSERT OR IGNORE INTO message_events (message_id, queue_id, recipient, kind, dsn, smtp_reply, relay, type, reputation, event_at, created_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$msg['id'], $e['qid'], $email, 'complaint', null, $e['reply'] ?? null, null, 'hard', 0, $e['ts'], gmdate('Y-m-d H:i:s')]
        )->rowCount();
        if ($new === 0) { $r['duplicates']++; return; }
        $r['events']++;
        self::bump($stats, $e['ts'], (int) $msg['domain_id'], 'complaints');
        $this->events->message('message.complained', $msg, ['source' => 'abuse_report', 'occurred_at' => $e['ts']]);
        // A complaint is permanent and outranks any earlier reason, so add() overwrites.
        $before = $this->suppressions->among([$email])[$email] ?? null;
        $this->suppressions->add($email, 'complaint', 'arf', null, $e['reply'] ?? null);
        if ($before !== 'complaint') $this->suppressionAdded($email, 'complaint', 'arf', (int) $msg['domain_id'], $e['reply'] ?? null);
        $this->db->query("UPDATE messages SET detail = 'complaint', updated_at = ? WHERE id = ?", [$e['ts'], $msg['id']]);
        $r['suppressed']++;
    }

    /**
     * Five soft failures in a row (no delivery between them) spread over at
     * least three days. One bad afternoon of retries must not suppress anyone,
     * and failures that blame our own sending reputation (4.7.x) never count.
     */
    private function checkSoftStreak(string $email, array &$r): void
    {
        $row = $this->db->one(
            "SELECT COUNT(*) AS n, MIN(event_at) AS first_at, MAX(event_at) AS last_at FROM message_events
             WHERE recipient = ? AND (kind IN ('deferred','expired') OR (kind = 'bounced' AND type = 'soft')) AND reputation = 0
               AND id > COALESCE((SELECT MAX(id) FROM message_events WHERE recipient = ? AND kind = 'sent'), 0)",
            [$email, $email]
        );
        if ($row === null || (int) $row['n'] < self::SOFT_STREAK) return;
        $span = strtotime($row['last_at'] . ' UTC') - strtotime($row['first_at'] . ' UTC');
        if ($span < self::SOFT_DAYS * 86400) return;
        $detail = $row['n'] . ' consecutive soft failures over ' . intdiv($span, 86400) . ' days';
        $before = $this->suppressions->among([$email])[$email] ?? null;
        $this->suppressions->addTemporary($email, 'soft_bounce', 'bounce', null, $detail, self::SOFT_EXPIRY_DAYS);
        if ($before === null) $this->suppressionAdded($email, 'soft_bounce', 'bounce', null, $detail);
        $r['suppressed']++;
    }

    private function suppressionAdded(string $email, string $reason, string $source, ?int $domainId, ?string $detail): void
    {
        $this->events->emit('suppression.added', $domainId, null, ['email' => $email, 'reason' => $reason, 'source' => $source, 'detail' => $detail]);
    }

    /** @param array<string,array<string,int>> $stats */
    private static function bump(array &$stats, string $ts, int $domainId, string $col): void
    {
        $key = substr($ts, 0, 10) . '|' . $domainId;
        $stats[$key][$col] = ($stats[$key][$col] ?? 0) + 1;
    }

    /** @param array<string,array<string,int>> $stats */
    private function flushStats(array $stats): void
    {
        foreach ($stats as $key => $c) {
            [$day, $domain] = explode('|', $key);
            $v = fn(string $k) => $c[$k] ?? 0;
            $this->db->query(
                'INSERT INTO daily_stats (day, domain_id, sent, delivered, bounced, deferred, complaints) VALUES (?,?,?,?,?,?,?)
                 ON CONFLICT(day, domain_id) DO UPDATE SET sent = sent + excluded.sent, delivered = delivered + excluded.delivered,
                 bounced = bounced + excluded.bounced, deferred = deferred + excluded.deferred, complaints = complaints + excluded.complaints',
                [$day, (int) $domain, $v('sent'), $v('delivered'), $v('bounced'), $v('deferred'), $v('complaints')]
            );
        }
    }
}
