<?php // tests/Ops/StoredStateTest.php
namespace App\Tests\Ops;
use App\Ops\{Blocklists, Throttle, WarmUp};
use PHPUnit\Framework\TestCase;

/** How stored values are read, wherever they are shown. */
final class StoredStateTest extends TestCase
{
    public function test_a_stored_warm_up_cap_is_a_number_at_least_one_or_off(): void
    {
        $this->assertSame(50, WarmUp::readCap(null, 50));
        $this->assertNull(WarmUp::readCap('off', 50));
        $this->assertSame(200, WarmUp::readCap('200', 50));
        $this->assertSame(1, WarmUp::readCap('0', 50));
    }

    public function test_a_stored_throttle_state_that_is_missing_or_unreadable_is_full_speed(): void
    {
        $this->assertSame(['level' => 0, 'clean' => 0], Throttle::readState(null));
        $this->assertSame(['level' => 0, 'clean' => 0], Throttle::readState('not json'));
        $this->assertSame(['level' => 2, 'clean' => 3], Throttle::readState('{"level":2,"clean":3}'));
    }

    public function test_a_blocklist_row_is_listed_unknown_or_clear(): void
    {
        $this->assertSame('listed', Blocklists::state(['listed' => 1, 'error' => 'timed out']));
        $this->assertSame('unknown', Blocklists::state(['listed' => 0, 'error' => 'timed out']));
        $this->assertSame('clear', Blocklists::state(['listed' => 0, 'error' => null]));
    }
}
