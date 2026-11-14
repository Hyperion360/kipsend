<?php // tests/Ops/ThrottleTest.php
namespace App\Tests\Ops;
use App\Ops\Throttle;

final class ThrottleTest extends OpsTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->spool . '/postfix';
    }

    private function throttle(?string $dir = 'default', bool $relay = false): Throttle
    {
        return new Throttle($this->db, $this->alerts, $dir === 'default' ? $this->dir : $dir, fn() => $this->now, $relay);
    }

    /** $total attempts to the address in the last hour, $slow of them deferred with a slow-down code. */
    private function attempts(string $domain, int $total, int $slow): void
    {
        $at = $this->stamp(-300);
        $id = $this->msg($at, 'deferred', null, 1, "x@$domain");
        for ($i = 0; $i < $total; $i++) {
            $i < $slow
                ? $this->event($id, 'deferred', $i % 2 ? '4.7.0' : '4.2.1', $at, 'soft', 1, $i % 2 ? 'said: 421-4.7.0 try later' : 'said: 421 4.2.1 slow down', "x@$domain")
                : $this->event($id, 'sent', '2.0.0', $at, 'none', 0, '250 ok', "x@$domain");
        }
    }

    public function test_in_relay_mode_throttling_is_skipped_and_nothing_is_written(): void
    {
        $this->attempts('gmail.com', 30, 10);
        $r = $this->throttle('default', true)->run();
        $this->assertSame([], $r['groups']);
        $this->assertFalse($r['written']);
        $this->assertSame(0, $this->throttle()->levels()['google']);
        $this->assertSame([], $this->emails());
        $this->assertFileDoesNotExist($this->dir . '/kipsend-throttle.cf');
    }

    public function test_a_provider_over_20_percent_with_enough_attempts_steps_down_one_level(): void
    {
        $this->attempts('gmail.com', 30, 10);
        $r = $this->throttle()->run();
        $this->assertSame(1, $r['groups']['google']['level']);
        $this->assertSame('down', $r['groups']['google']['change']);
        $this->assertSame(0, $r['groups']['microsoft']['level']);
        $this->assertStringContainsString('Slowing down mail to Google', $this->emails()[0]);
    }

    public function test_few_attempts_or_a_low_share_do_not_step_down(): void
    {
        $this->attempts('gmail.com', 19, 19); // too few attempts
        $this->attempts('outlook.com', 100, 20); // exactly 20 percent is not over
        $r = $this->throttle()->run();
        $this->assertSame(0, $r['groups']['google']['level']);
        $this->assertSame(0, $r['groups']['microsoft']['level']);
        $this->assertSame([], $this->emails());
    }

    public function test_it_walks_down_through_all_four_levels_and_stops(): void
    {
        $this->attempts('yahoo.com', 40, 20);
        $t = $this->throttle();
        $levels = [];
        for ($i = 0; $i < 5; $i++) $levels[] = $t->run()['groups']['yahoo']['level'];
        $this->assertSame([1, 2, 3, 3, 3], $levels);
        $this->assertCount(3, $this->emails(), 'one alert per step down, none once at the floor');
    }

    public function test_six_clean_runs_step_back_up_one_level(): void
    {
        $this->attempts('gmail.com', 30, 15);
        $t = $this->throttle();
        $t->run(); // level 1
        $this->db->query('DELETE FROM message_events');
        for ($i = 1; $i <= 5; $i++) $this->assertSame(1, $t->run()['groups']['google']['level'], "clean run $i");
        $this->assertSame(0, $t->run()['groups']['google']['level'], 'sixth clean run');
        $this->assertStringContainsString('Recovered', (fn(array $a) => end($a))($this->emails()));
    }

    public function test_a_bad_hour_resets_the_clean_count(): void
    {
        $this->attempts('gmail.com', 30, 15);
        $t = $this->throttle();
        $t->run();
        $this->db->query('DELETE FROM message_events');
        for ($i = 0; $i < 5; $i++) $t->run();
        $this->attempts('gmail.com', 30, 15);
        $this->assertSame(2, $t->run()['groups']['google']['level']);
        $this->db->query('DELETE FROM message_events');
        for ($i = 0; $i < 5; $i++) $this->assertSame(2, $t->run()['groups']['google']['level']);
    }

    public function test_the_postfix_fragment_has_slow_transports_and_a_transport_map(): void
    {
        $this->attempts('gmail.com', 30, 15);
        $t = $this->throttle();
        $t->run(); // google level 1: 2 connections
        $t->run(); // level 2: 1 connection
        $t->run(); // level 3: 1 connection, 5 minutes between
        $conf = file_get_contents($this->dir . '/kipsend-throttle.cf');
        $map = file_get_contents($this->dir . '/kipsend-transport');
        $this->assertStringContainsString("slowgoogle unix - - n - - smtp\n", $conf);
        $this->assertStringContainsString("slowgoogle_destination_concurrency_limit = 1\n", $conf);
        $this->assertStringContainsString("slowgoogle_destination_rate_delay = 300s\n", $conf);
        $this->assertStringContainsString("gmail.com slowgoogle:\n", $map);
        $this->assertStringContainsString("googlemail.com slowgoogle:\n", $map);
        $this->assertStringNotContainsString('slowyahoo', $conf);
        $this->assertStringNotContainsString('yahoo.com', $map);
        $this->assertSame([], glob($this->dir . '/*.tmp*'), 'written atomically, no temp file left');
    }

    public function test_level_two_text_and_a_clean_server_text(): void
    {
        $this->assertStringContainsString('full speed', $this->throttle()->render()['transport']);
        $this->attempts('hotmail.com', 30, 15);
        $t = $this->throttle();
        $t->run();
        $conf = $t->render()['conf'];
        $this->assertStringContainsString('slowmicrosoft_destination_concurrency_limit = 2', $conf);
        $this->assertStringContainsString('slowmicrosoft_destination_rate_delay = 0s', $conf);
        $this->assertStringContainsString("live.com slowmicrosoft:\n", $t->render()['transport']);
    }

    public function test_no_directory_means_no_files_and_no_reload_is_ever_attempted(): void
    {
        $this->attempts('gmail.com', 30, 15);
        $r = $this->throttle(null)->run();
        $this->assertFalse($r['written']);
    }
}
