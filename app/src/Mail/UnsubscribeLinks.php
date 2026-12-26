<?php // app/src/Mail/UnsubscribeLinks.php
namespace App\Mail;
use Kip\Database;

/** Who an unsubscribe link belongs to, remembered so the link can outlive the message row. */
final class UnsubscribeLinks
{
    /** Days a link keeps working after the send when the operator sets nothing (KIPSEND_UNSUBSCRIBE_DAYS). */
    public const DAYS = 30;

    /** The lifetime that applies: the delivery history answers for a link too, so it cannot be shorter than that. */
    public static function days(int $configured, int $historyDays): int
    {
        return max($configured, $historyDays);
    }

    public function __construct(private Database $db) {}

    public function remember(string $publicId, int $domainId, string $toEmail, string $createdAt): void
    {
        $this->db->query('INSERT INTO unsubscribe_links (public_id, domain_id, to_email, created_at) VALUES (?,?,?,?)', [$publicId, $domainId, $toEmail, $createdAt]);
    }

    /** @return array{to_email:string,domain_id:int}|null */
    public function find(string $publicId): ?array
    {
        // The message row answers for mail that was sent before links were remembered.
        return $this->db->one(
            'SELECT to_email, domain_id FROM unsubscribe_links WHERE public_id = ? UNION ALL SELECT to_email, domain_id FROM messages WHERE public_id = ? LIMIT 1',
            [$publicId, $publicId]
        );
    }
}
