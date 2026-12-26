<?php // tests/Bounce/ClassifierTest.php
namespace App\Tests\Bounce;
use App\Mail\Bounce\Classifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClassifierTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, ?string, string, string, bool, bool, bool}> */
    public static function table(): iterable
    {
        // kind, dsn, reply, type, message status, suppress now, counts soft, reputation
        yield 'sent' => ['sent', '2.0.0', 'ok', 'none', 'delivered', false, false, false];
        yield 'sent without dsn' => ['sent', null, null, 'none', 'delivered', false, false, false];
        yield 'user unknown' => ['bounced', '5.1.1', '550 no such user', 'hard', 'bounced', true, false, false];
        yield 'other address status 5.1.0 suppressed' => ['bounced', '5.1.0', null, 'hard', 'bounced', true, false, false];
        yield 'mailbox moved 5.1.6 suppressed' => ['bounced', '5.1.6', null, 'hard', 'bounced', true, false, false];
        yield 'bad domain 5.1.2' => ['bounced', '5.1.2', null, 'hard', 'bounced', true, false, false];
        yield 'recipient not found 5.1.10' => ['bounced', '5.1.10', 'RecipientNotFound', 'hard', 'bounced', true, false, false];
        yield 'account disabled' => ['bounced', '5.2.1', 'disabled', 'hard', 'bounced', true, false, false];
        yield 'domain not found 5.4.4' => ['bounced', '5.4.4', 'Host or domain name not found. Name service error', 'hard', 'bounced', true, false, false];
        yield 'domain not found lowercase' => ['bounced', '5.4.4', 'domain not found', 'hard', 'bounced', true, false, false];
        yield 'routing 5.4.4 other text' => ['bounced', '5.4.4', 'Unable to route', 'hard', 'bounced', false, false, false];
        yield 'routing 5.4.1' => ['bounced', '5.4.1', 'Recipient address rejected: Access denied', 'hard', 'bounced', false, false, false];
        yield 'mailbox full' => ['bounced', '5.2.2', 'Mailbox full', 'hard', 'bounced', false, false, false];
        yield 'policy block 5.7.1' => ['bounced', '5.7.1', 'blocked using Spamhaus', 'hard', 'bounced', false, false, true];
        yield 'policy 5.7.9' => ['bounced', '5.7.9', 'policy reasons', 'hard', 'bounced', false, false, true];
        yield 'syntax 5.1.3 not suppressed' => ['bounced', '5.1.3', null, 'hard', 'bounced', false, false, false];
        yield 'bounced without dsn' => ['bounced', null, 'weird', 'hard', 'bounced', false, false, false];
        yield 'bounced with garbage dsn' => ['bounced', 'abc', 'weird', 'hard', 'bounced', false, false, false];
        yield 'bounced with 4.x dsn' => ['bounced', '4.2.2', null, 'soft', 'bounced', false, true, false];
        yield 'bounced with 4.7.x dsn' => ['bounced', '4.7.28', null, 'soft', 'bounced', false, true, true];
        yield 'rate limit' => ['deferred', '4.7.0', 'rate limited', 'soft', 'deferred', false, true, true];
        yield 'quota soft' => ['deferred', '4.2.2', 'over quota', 'soft', 'deferred', false, true, false];
        yield 'connect timeout' => ['deferred', '4.4.1', 'Connection timed out', 'soft', 'deferred', false, true, false];
        yield 'deferred without dsn' => ['deferred', null, null, 'soft', 'deferred', false, true, false];
        yield 'expired' => ['expired', '4.4.7', 'gave up', 'soft', 'expired', false, true, false];
        yield 'expired without dsn' => ['expired', null, null, 'soft', 'expired', false, true, false];
    }

    #[DataProvider('table')]
    public function test_classification(string $kind, ?string $dsn, ?string $reply, string $type, string $status, bool $suppress, bool $soft, bool $reputation): void
    {
        $v = Classifier::classify($kind, $dsn, $reply);
        $this->assertSame($type, $v->type);
        $this->assertSame($status, $v->messageStatus);
        $this->assertSame($suppress, $v->suppressNow);
        $this->assertSame($soft, $v->countsSoft);
        $this->assertSame($reputation, $v->reputation);
        $this->assertSame($kind === 'sent', $v->resetsStreak);
    }

    public function test_unknown_kind_is_failed_and_harmless(): void
    {
        $v = Classifier::classify('rejected', null, null);
        $this->assertSame('failed', $v->messageStatus);
        $this->assertFalse($v->suppressNow);
        $this->assertFalse($v->countsSoft);
    }
}
