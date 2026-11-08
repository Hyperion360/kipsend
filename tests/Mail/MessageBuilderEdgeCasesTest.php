<?php
namespace App\Tests\Mail;
use App\Mail\{ApiError, MessageBuilder};
use PHPUnit\Framework\TestCase;

final class MessageBuilderEdgeCasesTest extends TestCase
{
    /** @return array<string,mixed> */
    private function message(string $references): array
    {
        return [
            'from_email' => 'a@example.com', 'from_name' => null, 'to' => 'b@example.net',
            'subject' => 'Hi', 'text' => 'Hello', 'html' => null, 'reply_to' => null,
            'headers' => ['References' => $references],
            'message_id' => 'x@example.com', 'date' => 1700000000, 'feedback_id' => '1:example.com:transactional:kipsend',
        ];
    }

    public function test_a_custom_header_value_of_900_bytes_is_accepted(): void
    {
        MessageBuilder::build($this->message(str_repeat('a', 900)));
        $this->addToAssertionCount(1);
    }

    public function test_a_custom_header_value_of_901_bytes_is_refused(): void
    {
        try {
            MessageBuilder::build($this->message(str_repeat('a', 901)));
            $this->fail('expected ApiError');
        } catch (ApiError $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('header_too_long', $e->errorCode);
        }
    }

    public function test_the_cap_counts_bytes_not_characters(): void
    {
        // 451 two-byte characters = 902 bytes.
        $this->expectException(ApiError::class);
        MessageBuilder::build($this->message(str_repeat("\u{00e9}", 451)));
    }

    public function test_a_long_folded_subject_is_not_capped(): void
    {
        $m = $this->message('x');
        $m['subject'] = str_repeat("\u{00e9}", 600);
        $this->assertStringContainsString('Subject: =?UTF-8?B?', MessageBuilder::build($m));
    }
}
