<?php // tests/Bounce/InboundRoutingTest.php
namespace App\Tests\Bounce;

use App\Mail\MessageBuilder;
use App\Mail\UnsubscribeTokens;
use App\Provider\Acs\AcsPayload;
use PHPUnit\Framework\TestCase;

final class InboundRoutingTest extends TestCase
{
    /** Reads the table the way Postfix does: matching ignores case by default, and the i flag turns that off. */
    private function accepts(string $address): bool
    {
        foreach (file(__DIR__ . '/../../deploy/postfix/bounce_recipients', FILE_IGNORE_NEW_LINES) as $line) {
            if ($line === '' || $line[0] === '#') continue;
            $this->assertSame(1, preg_match('#^/(.*)/(i?) OK$#', $line, $m), "Unreadable table line: $line");
            if (preg_match('/' . $m[1] . '/' . ($m[2] === 'i' ? '' : 'i'), $address) === 1) return true;
        }
        return false;
    }

    public function test_postfix_accepts_signed_unsubscribe_addresses_only(): void
    {
        $token = (new UnsubscribeTokens('secret'))->sign('msg_' . str_repeat('f0', 12));
        $this->assertTrue($this->accepts("unsubscribe+$token@bounces.example.com"));
        $this->assertTrue($this->accepts("unsub+$token@bounces.example.com"));
        $this->assertFalse($this->accepts('unsubscribe+short@bounces.example.com'));
        $this->assertFalse($this->accepts('unsubscribe+' . substr($token, 1) . '@bounces.example.com'));
        $this->assertFalse($this->accepts("unsubscribe+{$token}a@bounces.example.com"));
        $this->assertFalse($this->accepts("xunsubscribe+$token@bounces.example.com"));
        $this->assertFalse($this->accepts('anyone@bounces.example.com'));
    }

    public function test_postfix_accepts_the_dmarc_report_address(): void
    {
        $this->assertTrue($this->accepts('dmarc@bounces.example.com'));
        $this->assertTrue($this->accepts('DMARC@bounces.example.com'));
        $this->assertFalse($this->accepts('xdmarc@bounces.example.com'));
        $this->assertFalse($this->accepts('dmarc+x@bounces.example.com'));
    }

    public function test_the_pipe_routes_unsubscribe_mail_to_its_handler(): void
    {
        $bin = file_get_contents(__DIR__ . '/../../bin/ingest-bounce');
        $this->assertStringContainsString('UnsubscribeIngest', $bin);
    }

    public function test_the_header_omits_mailto_when_there_is_none(): void
    {
        $raw = MessageBuilder::build(['from_email' => 'a@example.com', 'from_name' => null, 'to' => 'b@dest.test', 'subject' => 's',
            'text' => 't', 'html' => null, 'reply_to' => null, 'headers' => [], 'message_id' => 'x@example.com', 'date' => 0,
            'feedback_id' => 'f', 'unsubscribe' => ['url' => 'https://s.test/u/t', 'mailto' => null]]);
        $this->assertStringContainsString("List-Unsubscribe: <https://s.test/u/t>\r\n", $raw);
        $this->assertStringContainsString("List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n", $raw);
        $this->assertStringNotContainsString('mailto:', $raw);
    }

    public function test_the_azure_body_keeps_the_link_when_there_is_no_mailto(): void
    {
        $headers = AcsPayload::fromInput(['from_email' => 'a@example.com', 'to' => 'b@dest.test', 'subject' => 's', 'text' => 't',
            'unsubscribe' => ['url' => 'https://s.test/u/t', 'mailto' => null]])['headers'];
        $this->assertSame('<https://s.test/u/t>', $headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
    }
}
