<?php // app/src/Dashboard/MessageList.php
namespace App\Dashboard;
use Kip\Database;

/** The messages screens: a filtered page of messages, and one message with its events. Each is one query. */
final class MessageList
{
    public const PER_PAGE = 25;
    public const STATUSES = ['queued', 'accepted', 'delivered', 'deferred', 'bounced', 'expired', 'failed', 'suppressed'];

    public function __construct(private Database $db) {}

    /**
     * @param array{status?:string, recipient?:string, domain?:string, from?:string, until?:string} $f
     * @return array{rows: list<array<string,mixed>>, domains: list<string>, more: bool}
     */
    public function page(array $f, int $page): array
    {
        $where = [];
        $p = [];
        if (($f['status'] ?? '') !== '') { $where[] = 'status = ?'; $p[] = $f['status']; }
        $rcpt = strtolower($f['recipient'] ?? '');
        if ($rcpt !== '') {
            if (str_ends_with($rcpt, '*')) {
                // A trailing * means "starts with": a range on the to_email index, not a LIKE scan.
                $prefix = rtrim($rcpt, '*');
                $where[] = 'to_email >= ? AND to_email < ?';
                array_push($p, $prefix, $prefix . "\u{10FFFF}");
            } else {
                $where[] = 'to_email = ?';
                $p[] = $rcpt;
            }
        }
        if (($f['domain'] ?? '') !== '') { $where[] = 'domain_id = (SELECT id FROM domains WHERE name = ?)'; $p[] = strtolower($f['domain']); }
        if (($f['from'] ?? '') !== '') { $where[] = 'created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
        if (($f['until'] ?? '') !== '') { $where[] = 'created_at < ?'; $p[] = gmdate('Y-m-d', strtotime($f['until'] . ' UTC') + 86400) . ' 00:00:00'; }
        // The page's ids are picked first, on an index alone, so sorting never reads stored messages.
        $sql = "SELECT 'm' AS k, m.id AS id, m.public_id AS a, m.to_email AS b, m.subject AS c, m.status AS d, d.name AS e, m.created_at AS f, m.detail AS g, m.spam_score AS h, m.spam_rating AS i
                  FROM (SELECT * FROM messages WHERE id IN (SELECT id FROM messages" . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
                . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?)) m JOIN domains d ON d.id = m.domain_id
                UNION ALL
                SELECT \'d\', id, name, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL FROM domains';
        // One extra row tells us whether an older page exists, so no COUNT(*) is needed.
        $rows = $this->db->all($sql, [...$p, self::PER_PAGE + 1, max(0, $page - 1) * self::PER_PAGE]);

        $msgs = [];
        $domains = [];
        foreach ($rows as $r) {
            if ($r['k'] === 'd') $domains[] = (string) $r['a']; else $msgs[] = $r;
        }
        // UNION ALL promises no order, so the page is put back in order here (at most 26 rows).
        usort($msgs, fn ($x, $y) => [$y['f'], $y['id']] <=> [$x['f'], $x['id']]);
        sort($domains);
        return ['rows' => array_slice($msgs, 0, self::PER_PAGE), 'domains' => $domains, 'more' => count($msgs) > self::PER_PAGE];
    }

    /** @return array{message: array<string,mixed>, events: list<array<string,mixed>>}|null */
    public function find(string $publicId): ?array
    {
        $rows = $this->db->all(
            'SELECT m.id, m.domain_id, (m.raw_message IS NOT NULL) AS has_raw, m.public_id, m.message_id, m.from_email, m.to_email, m.subject, m.status, m.detail, m.size, m.created_at, m.updated_at, m.spam_score, m.spam_rating, m.spam_categories,
                    d.name AS domain, k.name AS key_name, k.key_prefix,
                    e.id AS event_id, e.kind, e.queue_id, e.dsn, e.smtp_reply, e.relay, e.type, e.reputation, e.event_at
               FROM messages m
               JOIN domains d ON d.id = m.domain_id
               LEFT JOIN api_keys k ON k.id = m.api_key_id
               LEFT JOIN message_events e ON e.message_id = m.id
              WHERE m.public_id = ?',
            [$publicId]
        );
        if ($rows === []) return null;
        $events = [];
        foreach ($rows as $r) {
            if ($r['event_id'] !== null) $events[] = $r;
        }
        usort($events, fn ($x, $y) => [$x['event_at'], $x['event_id']] <=> [$y['event_at'], $y['event_id']]);
        return ['message' => $rows[0], 'events' => $events];
    }
}
