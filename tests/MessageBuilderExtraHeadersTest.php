<?php
namespace App\Tests;
use App\Mail\{ApiError, MessageBuilder};
use PHPUnit\Framework\TestCase;

final class MessageBuilderExtraHeadersTest extends TestCase
{
    /** @return array<string,mixed> */
    private function message(array $more = []): array
    {
        return $more + [
            'from_email' => 'a@example.com', 'from_name' => null, 'to' => 'b@example.net',
            'subject' => 'Hi', 'text' => 'Hello', 'html' => null, 'reply_to' => null, 'headers' => [],
            'message_id' => 'x@example.com', 'date' => 1700000000, 'feedback_id' => '1:example.com:transactional:kipsend',
        ];
    }

    public function test_extra_headers_are_written(): void
    {
        $raw = MessageBuilder::build($this->message(['extra' => ['X-SES-CONFIGURATION-SET' => 'ks']]));
        $this->assertStringContainsString("\r\nX-SES-CONFIGURATION-SET: ks\r\n", $raw);
    }

    public function test_no_extra_leaves_output_unchanged(): void
    {
        $this->assertSame(MessageBuilder::build($this->message()), MessageBuilder::build($this->message(['extra' => []])));
    }

    public function test_an_extra_value_with_a_line_break_is_refused(): void
    {
        try {
            MessageBuilder::build($this->message(['extra' => ['X-SES-CONFIGURATION-SET' => "ks\r\nBcc: x@y.z"]]));
            $this->fail('expected ApiError');
        } catch (ApiError $e) {
            $this->assertSame('invalid_header', $e->errorCode);
        }
    }
}
