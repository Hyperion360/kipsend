<?php // tests/Controllers/PasswordRuleTest.php
namespace App\Tests\Controllers;
use App\Controllers\AuthController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a new password may not be, however it is set. */
final class PasswordRuleTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function guessable(): array
    {
        return [
            'one letter' => [str_repeat('a', 15)],
            'two letters' => ['aaaaaaaabbbbbbbb'],
            'a short chunk repeated' => ['abc123abc123abc123'],
            'a word repeated' => ['sunshinesunshine'],
            'counting' => ['123456789012345'],
            'the alphabet' => ['abcdefghijklmnop'],
            'the alphabet backwards' => ['ZYXWVUTSRQPONML'],
            'the keyboard' => ['qwertyuiopasdfgh'],
            'the word password and a count' => ['Password123456789'],
            'the product name padded' => ['kipsendpassword1'],
            'the email address' => ['Robin@Example.test'],
            'the email name repeated' => ['robinrobinrobin1'],
            'the email name and a count' => ['robin123456789012'],
        ];
    }

    #[DataProvider('guessable')]
    public function test_what_a_guesser_tries_first_is_refused(string $password): void
    {
        $this->assertSame('That password is too easy to guess. Use a few unrelated words.',
            AuthController::passwordProblem($password, 'robin@example.test'));
    }

    public function test_an_ordinary_phrase_is_accepted_even_with_a_known_word_in_it(): void
    {
        foreach (['correct horse battery', 'brand-new-password', 'a-long-password', 'robin sings at dawn', 'Tr0ub4dor&3xtra!!'] as $password) {
            $this->assertNull(AuthController::passwordProblem($password, 'robin@example.test'), $password);
        }
    }

    public function test_a_very_short_email_name_is_not_searched_for(): void
    {
        $this->assertNull(AuthController::passwordProblem('a banana and a map', 'a@example.test'));
    }

    public function test_length_is_checked_first(): void
    {
        $this->assertSame('Password must be at least 15 characters.', AuthController::passwordProblem('fourteen-chars', 'robin@example.test'));
    }

    public function test_nothing_longer_than_1024_characters_is_examined(): void
    {
        $longest = implode('', array_map(static fn(int $i): string => hash('sha256', (string) $i), range(1, 16))); // 1024 characters
        $this->assertNull(AuthController::passwordProblem($longest, 'robin@example.test'));
        $this->assertSame('Password can be at most 1024 characters.', AuthController::passwordProblem($longest . 'x', 'robin@example.test'));
    }
}
