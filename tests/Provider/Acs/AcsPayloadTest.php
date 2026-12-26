<?php // tests/Provider/Acs/AcsPayloadTest.php
namespace App\Tests\Provider\Acs;
use App\Provider\Acs\AcsPayload;
use PHPUnit\Framework\TestCase;

final class AcsPayloadTest extends TestCase
{
    public function testBuildsTheRestBody(): void
    {
        $m = ['from_email' => 'hi@example.com', 'from_name' => 'Hi', 'to' => 'a@dest.test', 'subject' => 'Hello', 'text' => 'T', 'html' => '<b>H</b>',
            'reply_to' => 'r@example.com', 'headers' => ['X-Campaign' => 'c1'], 'feedback_id' => 'k:d:c:s',
            'unsubscribe' => ['url' => 'https://u.test/u/t', 'mailto' => 'unsubscribe+t@bounces.example.com'],
            'extra' => ['X-Kipsend-Id' => 'msg_1']];
        $b = AcsPayload::fromInput($m);
        $this->assertSame('hi@example.com', $b['senderAddress']);
        $this->assertSame([['address' => 'a@dest.test']], $b['recipients']['to']);
        $this->assertSame(['subject' => 'Hello', 'plainText' => 'T', 'html' => '<b>H</b>'], $b['content']);
        $this->assertSame([['address' => 'r@example.com']], $b['replyTo']);
        $this->assertSame('c1', $b['headers']['X-Campaign']);
        $this->assertSame('msg_1', $b['headers']['X-Kipsend-Id']);
        $this->assertSame('k:d:c:s', $b['headers']['Feedback-ID']);
        $this->assertSame('<https://u.test/u/t>, <mailto:unsubscribe+t@bounces.example.com>', $b['headers']['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $b['headers']['List-Unsubscribe-Post']);
        $this->assertTrue($b['userEngagementTrackingDisabled']);
    }

    public function testOmitsEmptyOptionalPartsAndKeepsHeadersAnObject(): void
    {
        $b = AcsPayload::fromInput(['from_email' => 'hi@example.com', 'from_name' => null, 'to' => 'a@dest.test', 'subject' => 'S', 'text' => 'T', 'html' => null,
            'reply_to' => null, 'headers' => [], 'feedback_id' => 'f']);
        $this->assertArrayNotHasKey('html', $b['content']);
        $this->assertArrayNotHasKey('replyTo', $b);
        $this->assertStringContainsString('"headers":{', json_encode($b));
    }

    public function testACallersHeaderCasingCannotSitBesideOurUnsubscribeHeaders(): void
    {
        $b = AcsPayload::fromInput(['from_email' => 'hi@example.com', 'from_name' => null, 'to' => 'a@dest.test', 'subject' => 'S', 'text' => 'T', 'html' => null,
            'reply_to' => null, 'headers' => ['list-unsubscribe' => '<mailto:other@example.org>', 'LIST-UNSUBSCRIBE-POST' => 'no', 'list-id' => 'news'], 'feedback_id' => 'f',
            'unsubscribe' => ['url' => 'https://u.test/u/t', 'mailto' => null]]);
        $this->assertSame(['List-Unsubscribe' => '<https://u.test/u/t>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click', 'List-Id' => 'news', 'Feedback-ID' => 'f'], $b['headers']);
    }
}
