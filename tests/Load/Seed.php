<?php // tests/Load/Seed.php
namespace App\Tests\Load;

/**
 * Fast bulk loaders that write straight to the SQLite file with raw PDO: one
 * prepared statement per table, 50,000 rows per transaction, durability off for
 * the loader connection only. The rows look like the ones the app writes.
 */
final class Seed
{
    private const CHUNK = 50_000;
    private const STATUSES = [['delivered', 85], ['bounced', 5], ['deferred', 3], ['expired', 2], ['queued', 1], ['failed', 1], ['suppressed', 3]];

    /** Deterministic public id in the real format (msg_ plus 24 hex). */
    public static function pid(int $i): string { return sprintf('msg_%024x', 0xA00000 + $i); }

    public static function rcpt(int $i): string { return 'user' . $i . '@dest' . ($i % 200) . '.test'; }

    public static function open(string $dir): \PDO
    {
        $pdo = new \PDO('sqlite:' . $dir . '/data.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA synchronous = OFF');       // loader only: a crash just means re-seeding
        $pdo->exec('PRAGMA busy_timeout = 60000');
        return $pdo;
    }

    /** Runs $fill($i) for 0..n-1 in chunked transactions. @param \Closure(int):void $fill */
    private static function chunks(\PDO $pdo, int $n, \Closure $fill): void
    {
        for ($from = 0; $from < $n; $from += self::CHUNK) {
            $pdo->beginTransaction();
            for ($i = $from, $to = min($n, $from + self::CHUNK); $i < $to; $i++) $fill($i);
            $pdo->commit();
        }
    }

    private static function statusFor(int $i): string
    {
        $r = ($i * 7919) % 100;   // spreads statuses without a random generator, so reruns match
        foreach (self::STATUSES as [$s, $w]) { if ($r < $w) return $s; $r -= $w; }
        return 'delivered';
    }

    /**
     * Messages (plus one delivery event and one queue link each) spread evenly over $spanDays
     * ending now, oldest first. Stored raw copies exist only for the last 7 days, like the app keeps them.
     *
     * @return int rows inserted
     */
    public static function messages(\PDO $pdo, int $n, int $spanDays, int $domains, int $keys, bool $events = true, ?string $only = null): int
    {
        $now = time();
        $span = $spanDays * 86400;
        $raw = "From: Load <hello@loadtest.example>\r\nTo: user@dest.test\r\nSubject: Your invoice is ready\r\nMessage-ID: <x@loadtest.example>\r\nDate: Sat, 07 Nov 2026 10:00:00 +0000\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . str_repeat("Thanks for your order. Your invoice is attached to this account.\r\n", 12);
        $m = $pdo->prepare('INSERT INTO messages (public_id, domain_id, api_key_id, message_id, from_email, to_email, subject, status, detail, size, created_at, updated_at, raw_message) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $e = $pdo->prepare('INSERT INTO message_events (message_id, queue_id, recipient, kind, dsn, smtp_reply, relay, type, reputation, event_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $q = $pdo->prepare('INSERT INTO queue_links (queue_id, message_id, created_at) VALUES (?,?,?)');
        $rawFrom = $now - 7 * 86400;
        self::chunks($pdo, $n, function (int $i) use ($m, $e, $q, $n, $now, $span, $domains, $keys, $raw, $rawFrom, $events, $only): void {
            $t = (int) ($now - $span + $span * ($i / $n));
            $at = gmdate('Y-m-d H:i:s', $t);
            $status = $only ?? self::statusFor($i);
            $pid = self::pid($i);
            $to = self::rcpt($i);
            $m->execute([$pid, 1 + $i % $domains, 1 + $i % $keys, "$pid@loadtest.example", 'hello@loadtest.example', $to, 'Your invoice ' . (1000 + $i % 9000) . ' is ready',
                $status, $status === 'bounced' ? '550 5.1.1 no such user' : null, 1500 + $i % 700, $at, $at, $t >= $rawFrom ? $raw : null]);
            if (!$events) return;
            $id = $i + 1; // AUTOINCREMENT ids run 1..n on a fresh table
            $qid = sprintf('%010X', $i);
            $kind = ['delivered' => 'sent', 'bounced' => 'bounced', 'deferred' => 'deferred', 'expired' => 'expired'][$status] ?? null;
            $q->execute([$qid, $id, $at]);
            if ($kind !== null) {
                $e->execute([$id, $qid, $to, $kind, $kind === 'sent' ? '2.0.0' : '5.1.1', '250 2.0.0 OK', 'mx.dest.test', $kind === 'bounced' ? 'hard' : 'none', 0, $at, $at]);
            }
        });
        // Day totals are the one thing the overview reads, so build them from the rows.
        $pdo->exec("INSERT OR REPLACE INTO daily_stats (day, domain_id, sent, delivered, bounced, deferred, complaints)
                    SELECT substr(created_at,1,10), domain_id, COUNT(*), SUM(status='delivered'), SUM(status='bounced'), SUM(status='deferred'), 0 FROM messages GROUP BY 1,2");
        return $n;
    }

    /** Suppressions: mostly permanent, some temporary (a share already expired). */
    public static function suppressions(\PDO $pdo, int $n): void
    {
        $s = $pdo->prepare('INSERT INTO suppressions (email, reason, source, dsn, detail, created_at, expires_at) VALUES (?,?,?,?,?,?,?)');
        $now = time();
        self::chunks($pdo, $n, function (int $i) use ($s, $now): void {
            $r = $i % 10;
            $at = gmdate('Y-m-d H:i:s', $now - ($i % 200) * 86400);
            $soft = $r === 9;
            $s->execute(["sup$i@blocked" . ($i % 500) . '.test', $soft ? 'soft_bounce' : ($r === 8 ? 'complaint' : ($r === 7 ? 'manual' : 'hard_bounce')), $soft ? 'bounce' : 'dashboard',
                $soft ? null : '5.1.1', $soft ? '5 consecutive soft failures over 4 days' : '550 5.1.1 user unknown', $at,
                $soft ? gmdate('Y-m-d H:i:s', $now + (($i % 40) - 10) * 86400) : null]);
        });
    }

    /** An outbox of $n events, all fanned out and delivered, spread over $spanDays: the bulk retention has to delete. */
    public static function webhookHistory(\PDO $pdo, int $n, int $spanDays): void
    {
        $now = time();
        $pdo->exec("INSERT INTO webhooks (url, secret, events, domain_id, active, since_event_id, created_at) VALUES ('https://hooks.load.test/in','whsec_x','message.delivered',NULL,1,0,'2026-01-01 00:00:00')");
        $e = $pdo->prepare('INSERT INTO webhook_events (public_id, event, domain_id, message_public_id, payload, fanned_out_at, created_at) VALUES (?,?,?,?,?,?,?)');
        $d = $pdo->prepare("INSERT INTO webhook_deliveries (webhook_id, event_id, attempt, status_code, duration_ms, next_attempt_at, state, attempted_at, created_at) VALUES (1,?,1,200,5,?,'delivered',?,?)");
        self::chunks($pdo, $n, function (int $i) use ($e, $d, $now, $n, $spanDays): void {
            $at = gmdate('Y-m-d H:i:s', (int) ($now - $spanDays * 86400 * (1 - $i / $n)));
            $e->execute([sprintf('evt_%024x', $i), 'message.delivered', 1, self::pid($i), '{"id":"evt","event":"message.delivered","data":{"to":"user@dest.test"}}', $at, $at]);
            $d->execute([$i + 1, $at, $at, $at]);
        });
    }

    /** An admin who can log in to the dashboard with the password "loadtest". */
    public static function admin(\PDO $pdo): void
    {
        $pdo->prepare("INSERT INTO users (email, password_hash, is_admin) VALUES ('boss@load.test', ?, 1)")->execute([password_hash('loadtest', PASSWORD_DEFAULT)]);
    }

    /** Folds the write-ahead log into the main file so sizes are honest and the next run starts clean. */
    public static function checkpoint(\PDO $pdo): void { $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)'); }
}
