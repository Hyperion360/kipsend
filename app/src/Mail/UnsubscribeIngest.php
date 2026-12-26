<?php // app/src/Mail/UnsubscribeIngest.php
namespace App\Mail;
use App\Webhooks\Emitter;
use Kip\Database;

/**
 * Handles a mail sent to the mailto: target of List-Unsubscribe
 * (unsubscribe+<token>@<bounce domain>). Only the signed token in the address
 * matters: it names the message, and the message names the recipient. The
 * body and headers are never read, so any mail client's wording works and
 * nothing in the body can aim the suppression at another address.
 * Content problems return a reason string; the caller exits 0 so Postfix
 * never bounces our own mailbox.
 */
final class UnsubscribeIngest
{
    // "unsub+" is accepted too, in case an alias was set up with the short form.
    private const LOCAL = '/(?:^|<)(?:unsubscribe|unsub)\+([a-z2-7]{45})@/i';

    public function __construct(private Database $db, private Suppressions $suppressions, private UnsubscribeTokens $tokens, private ?Emitter $events = null)
    {
        $this->events ??= new Emitter($db);
    }

    /** @return string "recorded" or "ignored: why" */
    public function handle(string $envelopeRecipient): string
    {
        if (!$this->tokens->ready()) return 'ignored: unsubscribe is not configured';
        if (preg_match(self::LOCAL, trim($envelopeRecipient), $m) !== 1) return 'ignored: no unsubscribe token';
        $pid = $this->tokens->verify(strtolower($m[1]));
        if ($pid === null) return 'ignored: bad token';
        $msg = (new UnsubscribeLinks($this->db))->find($pid);
        if ($msg === null) return 'ignored: unknown message';
        $this->suppressions->unsubscribe(strtolower($msg['to_email']), (int) $msg['domain_id'], 'mailto', $this->events);
        return 'recorded';
    }
}
