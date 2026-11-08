<?php // tests/Mail/IdempotencyTest.php
namespace App\Tests\Mail;
use App\Mail\{ApiError, Idempotency};
use App\Tests\Ops\OpsTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class IdempotencyTest extends OpsTestCase
{
    private function idem(int $offset = 0): Idempotency { return new Idempotency($this->db, fn() => $this->now + $offset); }

    public function test_the_first_call_reserves_and_a_repeat_with_the_same_body_replays(): void
    {
        $i = $this->idem();
        $this->assertNull($i->begin(1, 'k1', '{"a":1}'));
        $i->complete(1, 'k1', '{"messages":[]}');
        $this->assertSame('{"messages":[]}', $i->begin(1, 'k1', '{"a":1}'));
    }

    public function test_the_same_key_with_a_different_body_is_refused(): void
    {
        $i = $this->idem();
        $i->begin(1, 'k1', '{"a":1}');
        $i->complete(1, 'k1', '{}');
        try { $i->begin(1, 'k1', '{"a":2}'); $this->fail(); }
        catch (ApiError $e) { $this->assertSame(422, $e->status); $this->assertSame('idempotency_key_reused', $e->errorCode); }
    }

    public function test_a_repeat_while_the_first_is_running_gets_409(): void
    {
        $i = $this->idem();
        $i->begin(1, 'k1', '{"a":1}');
        try { $i->begin(1, 'k1', '{"a":1}'); $this->fail(); }
        catch (ApiError $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('idempotency_in_progress', $e->errorCode);
            $this->assertSame(['Retry-After' => '2'], $e->headers);
        }
    }

    public function test_another_api_key_cannot_replay_the_response(): void
    {
        $i = $this->idem();
        $i->begin(1, 'k1', '{"a":1}');
        $i->complete(1, 'k1', '{"secret":1}');
        $this->assertNull($i->begin(2, 'k1', '{"a":1}'));
    }

    public function test_release_frees_the_key_for_a_fixed_retry(): void
    {
        $i = $this->idem();
        $i->begin(1, 'k1', '{"a":1}');
        $i->release(1, 'k1');
        $this->assertNull($i->begin(1, 'k1', '{"a":2}'));
    }

    public function test_release_never_deletes_a_completed_answer(): void
    {
        $i = $this->idem();
        $i->begin(1, 'k1', '{"a":1}');
        $i->complete(1, 'k1', '{"done":1}');
        $i->release(1, 'k1');
        $this->assertSame('{"done":1}', $i->begin(1, 'k1', '{"a":1}'));
    }

    public function test_a_key_older_than_24_hours_is_purged_and_reusable(): void
    {
        $this->idem()->begin(1, 'k1', '{"a":1}');
        $this->idem()->complete(1, 'k1', '{}');
        $later = $this->idem(86400 + 1);
        $this->assertSame(1, $later->purgeExpired());
        $this->assertNull($later->begin(1, 'k1', '{"a":2}'));
    }

    public function test_a_key_inside_24_hours_is_kept(): void
    {
        $this->idem()->begin(1, 'k1', '{"a":1}');
        $this->assertSame(0, $this->idem(86400)->purgeExpired());
    }

    #[DataProvider('badKeys')]
    public function test_a_malformed_key_is_refused(string $key): void
    {
        try { $this->idem()->begin(1, $key, '{}'); $this->fail(); }
        catch (ApiError $e) { $this->assertSame(422, $e->status); $this->assertSame('invalid_idempotency_key', $e->errorCode); }
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM idempotency_keys')['n']);
    }

    /** @return iterable<string, array{string}> */
    public static function badKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 129)];
        yield 'space' => ['a b'];
        yield 'newline' => ["a\nb"];
        yield 'trailing newline' => ["ab\n"];
        yield 'unicode' => ["k\u{00e9}y"];
    }

    public function test_a_128_character_key_is_accepted(): void
    {
        $this->assertNull($this->idem()->begin(1, str_repeat('a', 128), '{}'));
    }
}
