<?php // tests/Ops/WarmUpTest.php
namespace App\Tests\Ops;
use App\Ops\WarmUp;

final class WarmUpTest extends OpsTestCase
{
    private function warm(int $start = 50, int $max = 20000): WarmUp
    {
        return new WarmUp($this->db, $start, $max, fn() => $this->now, $this->alerts);
    }

    /** A finished day (yesterday) with the given sends and bounces. */
    private function day(int $sends, int $bounces = 0, int $complaints = 0): void
    {
        $at = gmdate('Y-m-d 10:00:00', $this->now - 86400);
        for ($i = 0; $i < $sends; $i++) {
            $id = $this->msg($at);
            if ($i < $bounces) $this->event($id, 'bounced', '5.1.1', $at);
            elseif ($i < $bounces + $complaints) $this->event($id, 'complaint', null, $at);
        }
    }

    public function test_it_starts_at_the_configured_value(): void
    {
        $this->assertSame(50, $this->warm()->cap());
        $this->assertSame(75, $this->warm(75)->cap());
    }

    public function test_a_healthy_day_that_used_80_percent_doubles_the_cap(): void
    {
        $this->day(40);
        $r = $this->warm()->advance();
        $this->assertSame('raised', $r['action']);
        $this->assertSame(100, $r['cap']);
        $this->assertSame(100, $this->warm()->cap());
    }

    public function test_doubling_stops_at_the_maximum(): void
    {
        $w = $this->warm(50, 80);
        $w->set(60);
        $this->day(55);
        $this->assertSame(80, $w->advance()['cap']);
    }

    public function test_a_healthy_day_never_lowers_a_cap_set_above_the_maximum(): void
    {
        $w = $this->warm(50, 80);
        $w->set(100);
        $this->day(90);
        $r = $w->advance();
        $this->assertSame('held', $r['action']);
        $this->assertSame(100, $w->cap());
    }

    public function test_an_unhealthy_day_never_raises_a_cap_set_below_the_start(): void
    {
        $w = $this->warm();
        $w->set(10);
        $this->day(10, 2);
        $this->assertSame(10, $w->advance()['cap']);
        $this->assertSame(10, $w->cap());
    }

    public function test_an_unhealthy_day_at_the_floor_does_not_say_the_cap_was_lowered(): void
    {
        $this->day(50, 5);
        $r = $this->warm()->advance();
        $this->assertSame('held', $r['action']);
        $this->assertSame(50, $r['cap']);
        $this->assertStringContainsString('stays at 50', $r['detail']);
        $this->assertSame('warn', $this->db->one("SELECT state FROM alerts WHERE \"key\" = 'warmup'")['state']);
    }

    public function test_a_low_use_day_holds_the_cap(): void
    {
        $this->day(39); // under 80 percent of 50
        $r = $this->warm()->advance();
        $this->assertSame('held', $r['action']);
        $this->assertSame(50, $r['cap']);
    }

    public function test_an_empty_day_holds(): void
    {
        $this->assertSame('held', $this->warm()->advance()['action']);
    }

    public function test_an_unhealthy_day_halves_but_never_below_the_start(): void
    {
        $w = $this->warm();
        $w->set(400);
        $this->day(400, 10); // 2.5 percent bounced
        $r = $w->advance();
        $this->assertSame('lowered', $r['action']);
        $this->assertSame(200, $r['cap']);
        $this->assertSame('warn', $this->db->one("SELECT state FROM alerts WHERE \"key\" = 'warmup'")['state']);

        $w->set(60);
        $this->now += 86400;
        $this->day(60, 0, 1); // complaints 1.7 percent
        $this->assertSame(50, $w->advance()['cap']);
    }

    public function test_a_day_is_judged_once(): void
    {
        $this->day(40);
        $w = $this->warm();
        $w->advance();
        $this->assertSame('skipped', $w->advance()['action']);
        $this->assertSame(100, $w->cap());
    }

    public function test_it_does_nothing_while_off(): void
    {
        $w = $this->warm();
        $w->off();
        $this->assertNull($w->cap());
        $this->assertSame('off', $w->advance()['action']);
    }

    public function test_status_reports_todays_count(): void
    {
        $this->msg($this->stamp(-60));
        $this->msg($this->stamp(-60), 'suppressed');
        $this->assertSame(1, $this->warm()->status()['used_today']);
    }

    public function test_sent_today_ignores_suppressed_failed_and_older_rows_without_touching_events(): void
    {
        $this->msg($this->stamp(-60), 'delivered');
        $this->msg($this->stamp(-60), 'queued');
        $this->msg($this->stamp(-60), 'failed');
        $this->msg($this->stamp(-60), 'suppressed');
        $this->msg(gmdate('Y-m-d 23:59:59', $this->now - 86400), 'delivered');
        $sql = [];
        $this->db->onQuery(function (string $q) use (&$sql): void { $sql[] = $q; });
        $this->assertSame(2, WarmUp::sentToday($this->db, $this->now));
        $this->assertCount(1, $sql);
        $this->assertStringNotContainsString('message_events', $sql[0]);
    }
}
