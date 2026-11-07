<?php // app/src/Ops/RateWindow.php
namespace App\Ops;
use Kip\Database;

/**
 * Counts sends, address-or-reputation bounces and complaints over a span of
 * messages. One definition shared by the circuit breaker, warm-up and digest,
 * so they can never disagree about what a bounce is.
 *
 * Sent means a message that really went to the MTA: suppressed and failed
 * rows never left the building. A bounce counts only when it is a hard
 * failure that blames the address (5.1.x, 5.2.1, an unroutable domain, no code
 * at all) or our reputation (5.7.x). Mailbox full, message too big and
 * routing trouble are not the sender's fault, so they stay out.
 */
final class RateWindow
{
    private const BOUNCE = "e.kind = 'bounced' AND e.type = 'hard' AND (e.reputation = 1 OR e.dsn IS NULL OR e.dsn LIKE '5.1.%' OR e.dsn IN ('5.2.1', '5.4.4'))";

    /**
     * @param ?string $column 'domain_id', 'api_key_id' or null for everything
     * @param ?string $from inclusive UTC timestamp, null for no lower bound
     * @param ?string $to exclusive UTC timestamp, null for no upper bound
     * @return array{sends:int,bounces:int,complaints:int}
     */
    public static function measure(Database $db, ?string $column, ?int $id, ?string $from, ?string $to = null): array
    {
        $where = "m.status NOT IN ('suppressed', 'failed')";
        $args = [];
        if ($column !== null) { $where .= " AND m.$column = ?"; $args[] = $id; }
        if ($from !== null) { $where .= ' AND m.created_at >= ?'; $args[] = $from; }
        if ($to !== null) { $where .= ' AND m.created_at < ?'; $args[] = $to; }
        $row = $db->one(
            "SELECT COUNT(*) AS sends,
                    COALESCE(SUM(EXISTS(SELECT 1 FROM message_events e WHERE e.message_id = m.id AND " . self::BOUNCE . ")), 0) AS bounces,
                    COALESCE(SUM(EXISTS(SELECT 1 FROM message_events e WHERE e.message_id = m.id AND e.kind = 'complaint')), 0) AS complaints
             FROM messages m WHERE $where",
            $args
        );
        return ['sends' => (int) $row['sends'], 'bounces' => (int) $row['bounces'], 'complaints' => (int) $row['complaints']];
    }

    /**
     * Start of the window "the larger of the last N sent messages or the last
     * H hours": the earlier of the two cut-offs. Null means no lower bound
     * (fewer than N messages exist in total, so all of them count).
     */
    public static function windowStart(Database $db, string $column, int $id, int $messages, int $hours, int $now): ?string
    {
        $dayAgo = gmdate('Y-m-d H:i:s', $now - $hours * 3600);
        $nth = $db->one(
            "SELECT created_at FROM messages WHERE $column = ? AND status NOT IN ('suppressed', 'failed')
             ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET " . max(0, $messages - 1),
            [$id]
        );
        if ($nth === null) return null;
        return min($dayAgo, (string) $nth['created_at']);
    }
}
