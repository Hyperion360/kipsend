<?php // tests/Support/InputTest.php
use App\Support\Input;
use Kip\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InputTest extends TestCase
{
    #[DataProvider('values')]
    public function test_a_field_reads_as_trimmed_text_and_anything_else_as_empty(mixed $sent, string $read): void
    {
        $request = new Request('POST', '/', [], ['name' => $sent], []);

        $this->assertSame($read, Input::str($request, 'name'));
    }

    /** @return iterable<string,array{mixed,string}> */
    public static function values(): iterable
    {
        yield 'padded text' => ["  a b \r\n", 'a b'];
        yield 'a number' => [42, '42'];
        yield 'a list, as name[]=x sends it' => [['x'], ''];
        yield 'a nested map' => [['a' => ['b' => 'c']], ''];
        yield 'null' => [null, ''];
    }

    public function test_a_field_that_was_not_sent_reads_as_empty(): void
    {
        $this->assertSame('', Input::str(new Request('POST', '/', [], [], []), 'name'));
    }
}
