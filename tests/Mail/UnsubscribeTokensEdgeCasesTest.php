<?php // tests/Mail/UnsubscribeTokensEdgeCasesTest.php
namespace App\Tests\Mail;

use App\Mail\{ApiError, UnsubscribeTokens};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What makes a link verify, every way a token can be damaged, and which paths get rewritten for the router. */
final class UnsubscribeTokensEdgeCasesTest extends TestCase
{
    private const ID = 'msg_0123456789abcdef01234567';
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    private function tokens(string $secret = 'secret-one'): UnsubscribeTokens { return new UnsubscribeTokens($secret, 'https://send.example.net'); }

    public function test_a_token_is_45_lowercase_base32_characters_and_verifies_back_to_its_id(): void
    {
        $t = $this->tokens()->sign(self::ID);
        $this->assertMatchesRegularExpression('/^[a-z2-7]{45}$/', $t);
        $this->assertSame(self::ID, $this->tokens()->verify($t));
    }

    public function test_signing_is_deterministic_and_a_different_id_or_secret_gives_a_different_token(): void
    {
        $a = $this->tokens()->sign(self::ID);
        $this->assertSame($a, $this->tokens()->sign(self::ID));
        $this->assertNotSame($a, $this->tokens()->sign('msg_0123456789abcdef01234568'));
        $this->assertNotSame($a, $this->tokens('secret-two')->sign(self::ID));
        $this->assertNull($this->tokens('secret-two')->verify($a), 'a rotated secret retires old links');
    }

    public function test_the_id_part_of_the_token_is_not_secret_but_cannot_be_moved_to_another_id(): void
    {
        $t = $this->tokens()->sign(self::ID);
        $other = $this->tokens()->sign('msg_ffffffffffffffffffffffff');
        $this->assertNull($this->tokens()->verify(substr($other, 0, 19) . substr($t, 19)), 'splicing two tokens breaks the MAC');
    }

    /** @return array<string, array{string}> */
    public static function badIds(): array
    {
        return [
            'empty' => [''], 'no prefix' => ['0123456789abcdef01234567'], 'wrong prefix' => ['mid_0123456789abcdef01234567'],
            'too short' => ['msg_0123456789abcdef0123456'], 'too long' => ['msg_0123456789abcdef012345678'],
            'upper case hex' => ['msg_0123456789ABCDEF01234567'], 'non hex' => ['msg_0123456789abcdefghijklmn'],
            'trailing newline' => ["msg_0123456789abcdef01234567\n"], 'leading space' => [' msg_0123456789abcdef01234567'],
        ];
    }

    #[DataProvider('badIds')]
    public function test_a_malformed_message_id_cannot_be_signed(string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tokens()->sign($id);
    }

    public function test_without_a_secret_nothing_is_signed_or_verified_and_the_error_is_a_500(): void
    {
        foreach ([null, ''] as $secret) {
            $t = new UnsubscribeTokens($secret);
            $this->assertFalse($t->ready());
            try {
                $t->sign(self::ID);
                $this->fail('signing needs a secret');
            } catch (ApiError $e) {
                $this->assertSame(500, $e->status);
                $this->assertSame('unsubscribe_unavailable', $e->errorCode);
            }
            $this->assertNull($t->verify($this->tokens()->sign(self::ID)));
        }
        $this->assertFalse((new UnsubscribeTokens())->ready());
        $this->assertTrue($this->tokens()->ready());
    }

    public function test_an_unready_instance_is_checked_before_the_id_so_a_bad_id_does_not_leak_a_different_error(): void
    {
        $this->expectException(ApiError::class);
        (new UnsubscribeTokens(null))->sign('not an id');
    }

    /** @return array<string, array{callable}> */
    public static function damagedTokens(): array
    {
        return [
            'empty' => [fn($t) => ''],
            'one short' => [fn($t) => substr($t, 0, 44)],
            'one long' => [fn($t) => $t . 'a'],
            'upper cased' => [fn($t) => strtoupper($t)],
            'a character outside the alphabet' => [fn($t) => substr($t, 0, 10) . '1' . substr($t, 11)],
            'a padding character' => [fn($t) => substr($t, 0, 44) . '='],
            'a space' => [fn($t) => substr($t, 0, 44) . ' '],
            'a trailing newline' => [fn($t) => substr($t, 0, 44) . "\n"],
            'a leading newline' => [fn($t) => "\n" . substr($t, 0, 44)],
            'a nul byte' => [fn($t) => substr($t, 0, 44) . "\0"],
            'a changed first character' => [fn($t) => self::flip($t, 0)],
            'a changed middle character' => [fn($t) => self::flip($t, 22)],
            'a changed id character' => [fn($t) => self::flip($t, 5)],
            'a changed mac character' => [fn($t) => self::flip($t, 40)],
            'reversed' => [fn($t) => strrev($t)],
        ];
    }

    private static function flip(string $t, int $i): string
    {
        $t[$i] = $t[$i] === 'a' ? 'b' : 'a';
        return $t;
    }

    #[DataProvider('damagedTokens')]
    public function test_any_damage_to_a_token_makes_it_not_verify(callable $damage): void
    {
        $t = $this->tokens()->sign(self::ID);
        $this->assertNull($this->tokens()->verify($damage($t)));
    }

    public function test_the_last_character_has_spare_bits_and_the_second_spelling_is_refused(): void
    {
        $t = $this->tokens()->sign(self::ID);
        $last = strpos(self::ALPHABET, $t[44]);
        // 28 bytes = 224 bits = 44 full groups of five plus four bits; the 45th character's last bit is unused.
        $twin = $t;
        $twin[44] = self::ALPHABET[$last ^ 1];
        $this->assertNotSame($t, $twin);
        $this->assertNull($this->tokens()->verify($twin), 'the same bytes spelled a second way are not the same link');
        $this->assertSame(self::ID, $this->tokens()->verify($t));
    }

    public function test_every_one_of_a_hundred_signed_ids_round_trips(): void
    {
        $t = $this->tokens('another secret');
        for ($i = 0; $i < 100; $i++) {
            $id = 'msg_' . bin2hex(random_bytes(12));
            $this->assertSame($id, $t->verify($t->sign($id)), $id);
        }
    }

    public function test_the_extreme_ids_round_trip(): void
    {
        foreach (['msg_000000000000000000000000', 'msg_ffffffffffffffffffffffff'] as $id) {
            $this->assertSame($id, $this->tokens()->verify($this->tokens()->sign($id)));
        }
    }

    // ---- routeUri ----

    public function test_a_well_formed_token_path_is_sent_to_the_go_action_and_the_query_is_kept(): void
    {
        $t = $this->tokens()->sign(self::ID);
        $this->assertSame("/u/go/$t", UnsubscribeTokens::routeUri("/u/$t"));
        $this->assertSame("/u/go/$t?x=1&y=2", UnsubscribeTokens::routeUri("/u/$t?x=1&y=2"));
        $this->assertSame("/u/go/$t?", UnsubscribeTokens::routeUri("/u/$t?"));
    }

    /** @return array<string, array{string}> */
    public static function untouchedPaths(): array
    {
        $t = str_repeat('a', 45);
        return [
            'a short token' => ['/u/' . str_repeat('a', 44)],
            'a long token' => ['/u/' . str_repeat('a', 46)],
            'a trailing slash' => ["/u/$t/"],
            'a trailing newline' => ["/u/$t\n"],
            'a fragment instead of a query' => ["/u/$t#x"],
            'upper case' => ['/u/' . str_repeat('A', 45)],
            'a digit outside the alphabet' => ['/u/' . str_repeat('1', 45)],
            'a different prefix' => ["/x/u/$t"],
            'no leading slash' => ["u/$t"],
            'the go action itself' => ["/u/go/$t"],
            'the bare route' => ['/u'],
            'the api' => ['/v1/send'],
            'empty' => [''],
        ];
    }

    #[DataProvider('untouchedPaths')]
    public function test_every_other_path_is_left_exactly_as_it_was(string $uri): void
    {
        $this->assertSame($uri, UnsubscribeTokens::routeUri($uri));
    }

    public function test_the_url_joins_the_base_and_the_token_with_exactly_one_slash(): void
    {
        $this->assertSame('https://send.example.net/u/tok', $this->tokens()->url('tok'));
        $this->assertSame('https://send.example.net/u/tok', (new UnsubscribeTokens('s', 'https://send.example.net///'))->url('tok'));
        $this->assertSame('http://localhost/u/tok', (new UnsubscribeTokens('s'))->url('tok'));
        $this->assertSame('https://send.example.net/app/u/tok', (new UnsubscribeTokens('s', 'https://send.example.net/app/'))->url('tok'));
    }
}
