<?php // tests/Support/TextTest.php
use App\Support\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextTest extends TestCase
{
    #[DataProvider('cuts')]
    public function test_clip_keeps_at_most_the_byte_limit_without_splitting_a_character(string $text, int $bytes, string $kept): void
    {
        $this->assertSame($kept, Text::clip($text, $bytes));
    }

    /** @return iterable<string,array{string,int,string}> */
    public static function cuts(): iterable
    {
        yield 'short text is untouched' => ['abc', 10, 'abc'];
        yield 'exactly at the limit' => ['abc', 3, 'abc'];
        yield 'one byte over' => ['abcd', 3, 'abc'];
        yield 'a two byte letter straddling the limit is dropped whole' => ["ab\u{e9}", 3, 'ab'];
        yield 'a four byte emoji straddling the limit is dropped whole' => ["a\u{1F600}b", 4, 'a'];
        yield 'nothing fits' => ["\u{1F600}", 3, ''];
    }

    public function test_clip_always_returns_valid_utf8(): void
    {
        $out = Text::clip("ok\xff\xfe\xc3", 20);

        $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
        $this->assertStringStartsWith('ok', $out);
    }
}
