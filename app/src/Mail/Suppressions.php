<?php // app/src/Mail/Suppressions.php
namespace App\Mail;
use App\Ops\Settings;
use App\Webhooks\Emitter;
use Kip\Database;

/** The do-not-send list. Addresses are compared lowercased. */
final class Suppressions
{
    public function __construct(private Database $db) {}

    /**
     * Which of these addresses are currently suppressed, as a lowercase-email => reason map.
     * One query for the whole batch.
     *
     * @param list<string> $emails
     * @return array<string, string>
     */
    public function among(array $emails): array
    {
        if ($emails === []) return [];
        $emails = array_values(array_unique(array_map('strtolower', $emails)));
        $in = implode(',', array_fill(0, count($emails), '?'));
        $rows = $this->db->all(
            "SELECT email, reason FROM suppressions WHERE email IN ($in) AND (expires_at IS NULL OR expires_at > ?)",
            [...$emails, gmdate('Y-m-d H:i:s')]
        );
        $out = [];
        foreach ($rows as $r) $out[$r['email']] = $r['reason'];
        return $out;
    }

    public function add(string $email, string $reason, string $source, ?string $dsn = null, ?string $detail = null, ?string $expiresAt = null): void
    {
        $this->db->query(
            'INSERT INTO suppressions (email, reason, source, dsn, detail, created_at, expires_at) VALUES (?,?,?,?,?,?,?)
             ON CONFLICT(email) DO UPDATE SET reason = excluded.reason, source = excluded.source, dsn = excluded.dsn,
             detail = excluded.detail, expires_at = excluded.expires_at',
            [strtolower($email), $reason, $source, $dsn, $detail, gmdate('Y-m-d H:i:s'), $expiresAt]
        );
        $this->markDirty();
    }

    public function remove(string $email): void
    {
        $this->db->query('DELETE FROM suppressions WHERE email = ?', [strtolower($email)]);
        $this->markDirty();
    }

    /**
     * A permanent suppression (hard bounce). It replaces a soft or expired row
     * but never downgrades another permanent one, such as a complaint. A bulk caller passes
     * $markDirty = false and calls markDirty() once after its loop.
     */
    public function addPermanent(string $email, string $reason, string $source, ?string $dsn = null, ?string $detail = null, bool $markDirty = true): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->query(
            'INSERT INTO suppressions (email, reason, source, dsn, detail, created_at, expires_at) VALUES (?,?,?,?,?,?,NULL)
             ON CONFLICT(email) DO UPDATE SET reason = excluded.reason, source = excluded.source, dsn = excluded.dsn,
             detail = excluded.detail, created_at = excluded.created_at, expires_at = NULL
             WHERE suppressions.expires_at IS NOT NULL',
            [strtolower($email), $reason, $source, $dsn, $detail, $now]
        );
        if ($markDirty) $this->markDirty();
    }

    /**
     * An unsubscribe, from the one-click link or the mailto address: permanent, and announced
     * in the same transaction as the suppression.
     */
    public function unsubscribe(string $email, int $domainId, string $source, Emitter $events): void
    {
        \App\Support\Tx::run($this->db, fn () => $this->addPermanentAndAnnounce($events, $email, 'unsubscribe', $source, $domainId));
    }

    /**
     * addPermanent() that also emits suppression.added, only when the list really changed: a new
     * address, or a soft bounce made permanent. A repeat (a retried one-click call) emits nothing.
     * Call it inside a transaction, so the event commits together with the row.
     */
    public function addPermanentAndAnnounce(Emitter $events, string $email, string $reason, string $source, int $domainId, ?string $dsn = null, ?string $detail = null): void
    {
        $before = $this->among([$email])[$email] ?? null;
        $this->addPermanent($email, $reason, $source, $dsn, $detail);
        if ($before === null || $before === 'soft_bounce') {
            $events->emit('suppression.added', $domainId, null, ['email' => $email, 'reason' => $reason, 'source' => $source, 'detail' => $detail]);
        }
    }

    /**
     * A temporary suppression (soft bounce streak) that lapses after $days, or at $expiresAt (UTC).
     * It never replaces a live suppression, only fills a gap or an expired row.
     * A bulk caller passes $markDirty = false, as for addPermanent().
     */
    public function addTemporary(string $email, string $reason, string $source, ?string $dsn = null, ?string $detail = null, int $days = 30, ?string $expiresAt = null, bool $markDirty = true): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->query(
            'INSERT INTO suppressions (email, reason, source, dsn, detail, created_at, expires_at) VALUES (?,?,?,?,?,?,?)
             ON CONFLICT(email) DO UPDATE SET reason = excluded.reason, source = excluded.source, dsn = excluded.dsn,
             detail = excluded.detail, created_at = excluded.created_at, expires_at = excluded.expires_at
             WHERE suppressions.expires_at IS NOT NULL AND suppressions.expires_at <= excluded.created_at',
            [strtolower($email), $reason, $source, $dsn, $detail, $now, $expiresAt ?? gmdate('Y-m-d H:i:s', time() + $days * 86400)]
        );
        if ($markDirty) $this->markDirty();
    }

    /**
     * Lifts a suppression only if it is the given reason (a delivery proves a soft one wrong).
     *
     * @return bool true when a row was actually removed, so callers emit the event only for real changes
     */
    public function removeIfReason(string $email, string $reason): bool
    {
        $removed = $this->db->query('DELETE FROM suppressions WHERE email = ? AND reason = ?', [strtolower($email), $reason])->rowCount() > 0;
        if ($removed) $this->markDirty();
        return $removed;
    }

    /**
     * Tells the next cron run that the Postfix lookup file is out of date. It is
     * a nudge, not a record: the hourly run rewrites the file regardless, so a
     * database without the settings table (an old test fixture) just skips it.
     */
    public function markDirty(): void
    {
        try {
            (new Settings($this->db))->set(SuppressMap::DIRTY_KEY, '1');
        } catch (\PDOException) {
        }
    }

    /**
     * Deletes lapsed rows. Lookups already ignore them, this just keeps the table small.
     * Each one is announced as suppression.removed (source "expired"), in the same transaction as the delete.
     */
    public function purgeExpired(): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $events = new Emitter($this->db);
        return \App\Support\Tx::run($this->db, function () use ($events, $now) {
            $rows = $this->db->all('SELECT email, reason FROM suppressions WHERE expires_at IS NOT NULL AND expires_at <= ?', [$now]);
            $n = $this->db->query('DELETE FROM suppressions WHERE expires_at IS NOT NULL AND expires_at <= ?', [$now])->rowCount();
            foreach ($rows as $r) $events->emit('suppression.removed', null, null, ['email' => $r['email'], 'reason' => $r['reason'], 'source' => 'expired']);
            if ($n > 0) $this->markDirty();
            return $n;
        });
    }
}
