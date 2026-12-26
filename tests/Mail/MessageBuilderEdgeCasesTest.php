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

    private function unsubscribable(): array
    {
        return $this->message('x') + ['unsubscribe' => ['url' => 'https://mail.example.com/u/token', 'mailto' => 'unsubscribe@example.com']];
    }

    public function test_long_non_ascii_text_still_builds_with_one_click_unsubscribe(): void
    {
        $m = $this->unsubscribable();
        $m['subject'] = str_repeat("\u{00e9}", 100);
        $m['from_name'] = str_repeat("\u{00fc}", 60);
        $out = MessageBuilder::build($m);
        $this->assertStringContainsString("Subject: =?UTF-8?B?", $out);
        $this->assertStringContainsString('List-Unsubscribe-Post: List-Unsubscribe=One-Click', $out);
    }

    /** @return iterable<string,array{string,mixed}> */
    public static function injections(): iterable
    {
        $bad = "a\r\nBcc: x@evil.test";
        yield 'subject' => ['subject', $bad];
        yield 'from name' => ['from_name', $bad];
        yield 'from address' => ['from_email', $bad];
        yield 'to' => ['to', $bad];
        yield 'reply to' => ['reply_to', $bad];
        yield 'custom header' => ['headers', ['References' => $bad]];
        yield 'unsubscribe address' => ['unsubscribe', ['url' => 'https://mail.example.com/u/t', 'mailto' => $bad]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('injections')]
    public function test_line_breaks_are_refused_with_unsubscribe_on(string $field, mixed $value): void
    {
        $m = $this->unsubscribable();
        $m[$field] = $value;
        $this->expectException(ApiError::class);
        $this->expectExceptionMessage('Header values cannot contain line breaks.');
        MessageBuilder::build($m);
    }
}
