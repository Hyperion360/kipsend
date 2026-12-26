<?php // tests/Ops/ThrottleEdgeCasesTest.php
namespace App\Tests\Ops;

use App\Ops\{Settings, Throttle};

/** Rate windows and thresholds, how state is stored and recovered, and the Postfix files. */
final class ThrottleEdgeCasesTest extends OpsTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->spool . '/postfix';
    }

    private function throttle(?string $dir = 'default'): Throttle
    {
        return new Throttle($this->db, $this->alerts, $dir === 'default' ? $this->dir : $dir, fn() => $this->now);
    }

    /** $total attempts at $secondsAgo, $slow of them deferred with the given code. */
    private function attempts(string $domain, int $total, int $slow, int $secondsAgo = 300, ?string $dsn = '4.7.0', string $reply = 'said: 421 try later'): void
    {
        $at = $this->stamp(-$secondsAgo);
        $id = $this->msg($at, 'deferred', null, 1, "x@$domain");
        for ($i = 0; $i < $total; $i++) {
            $i < $slow
                ? $this->event($id, 'deferred', $dsn, $at, 'soft', 1, $reply, "x@$domain")
                : $this->event($id, 'sent', '2.0.0', $at, 'none', 0, '250 ok', "x@$domain");
        }
    }

    private function level(string $group): int { return $this->throttle()->levels()[$group]; }

    // ---- the measuring window and the 20 percent line ----

    public function test_twenty_attempts_with_five_slow_is_over_the_line_and_four_is_not(): void
    {
        $this->attempts('gmail.com', 20, 4); // exactly 20 percent
        $this->assertSame('none', $this->throttle()->run()['groups']['google']['change']);
        $this->attempts('outlook.com', 20, 5); // 25 percent
        $this->assertSame('down', $this->throttle()->run()['groups']['microsoft']['change']);
    }

    public function test_exactly_twenty_attempts_count_and_nineteen_do_not_whatever_the_share(): void
    {
        $this->attempts('gmail.com', 19, 19);
        $this->assertSame('none', $this->throttle()->run()['groups']['google']['change']);
        $this->attempts('gmail.com', 1, 1);
        $r = $this->throttle()->run()['groups']['google'];
        $this->assertSame([20, 20, 'down'], [$r['attempts'], $r['deferred'], $r['change']]);
    }

    public function test_only_the_last_hour_counts_and_the_cut_is_inclusive(): void
    {
        $this->attempts('gmail.com', 30, 30, 3601); // one second too old
        $this->assertSame([0, 0], [$this->throttle()->run()['groups']['google']['attempts'], 0]);
        $this->attempts('gmail.com', 30, 30, 3600); // exactly at the edge
        $r = $this->throttle()->run()['groups']['google'];
        $this->assertSame([30, 30], [$r['attempts'], $r['deferred']]);
    }

    public function test_both_slow_down_signals_count_and_other_deferrals_do_not(): void
    {
        $this->attempts('gmail.com', 10, 10, 60, '4.7.1', 'said: something');          // by code only
        $this->attempts('gmail.com', 10, 10, 60, '4.2.1', 'said: 421 4.2.1 busy');     // by reply only, 421 inside
        $this->attempts('gmail.com', 10, 10, 60, '4.2.1', '421 starts the reply');     // by reply only, 421 first
        $this->attempts('gmail.com', 10, 10, 60, '4.2.2', 'mailbox full');             // an ordinary deferral
        $this->attempts('gmail.com', 10, 10, 60, null, 'connection timed out');       // no code at all
        $r = $this->throttle()->run()['groups']['google'];
        $this->assertSame([50, 30], [$r['attempts'], $r['deferred']]);
    }

    public function test_a_421_without_the_trailing_space_inside_a_longer_number_does_not_count(): void
    {
        $this->attempts('gmail.com', 25, 25, 60, '4.2.1', 'said: 4210 odd');
        $this->assertSame(0, $this->throttle()->run()['groups']['google']['deferred']);
    }

    public function test_a_slow_down_code_on_a_bounce_or_a_send_is_an_attempt_but_not_a_deferral(): void
    {
        $at = $this->stamp(-60);
        $id = $this->msg($at, 'bounced', null, 1, 'x@gmail.com');
        for ($i = 0; $i < 25; $i++) $this->event($id, $i % 2 ? 'bounced' : 'sent', '4.7.0', $at, 'hard', 0, '421 nope', 'x@gmail.com');
        $r = $this->throttle()->run()['groups']['google'];
        $this->assertSame([25, 0], [$r['attempts'], $r['deferred']]);
    }

    public function test_other_event_kinds_are_not_attempts(): void
    {
        $at = $this->stamp(-60);
        $id = $this->msg($at, 'queued', null, 1, 'x@gmail.com');
        for ($i = 0; $i < 30; $i++) $this->event($id, 'queued', null, $at, 'none', 0, null, 'x@gmail.com');
        $this->assertSame(0, $this->throttle()->run()['groups']['google']['attempts']);
    }

    public function test_domains_are_matched_by_exact_name_after_the_at_sign(): void
    {
        $this->attempts('notgmail.com', 30, 30);
        $this->attempts('gmail.com.evil.test', 30, 30);
        $this->attempts('mail.gmail.com', 30, 30);
        $this->assertSame(0, $this->throttle()->run()['groups']['google']['attempts']);
        $this->attempts('googlemail.com', 25, 25);
        $this->assertSame(25, $this->throttle()->run()['groups']['google']['attempts'], 'the second google domain counts too');
        $this->assertSame(0, $this->throttle()->run()['groups']['microsoft']['attempts']);
    }

    public function test_every_listed_provider_domain_is_measured_for_its_own_group(): void
    {
        foreach (Throttle::GROUPS as $group => $domains) {
            foreach ($domains as $d) $this->attempts($d, 20, 20);
        }
        $r = $this->throttle()->run()['groups'];
        foreach (Throttle::GROUPS as $group => $domains) {
            $this->assertSame(20 * count($domains), $r[$group]['attempts'], $group);
            $this->assertSame('down', $r[$group]['change'], $group);
        }
    }

    // ---- levels, recovery, stored state ----

    public function test_the_ladder_stops_at_the_bottom_and_the_message_names_the_slowest_pace(): void
    {
        $this->attempts('gmail.com', 30, 30);
        for ($i = 0; $i < 6; $i++) $r = $this->throttle()->run();
        $this->assertSame([3, 'none'], [$r['groups']['google']['level'], $r['groups']['google']['change']]);
        $this->assertStringContainsString('one delivery every 5 minutes', implode("\n", $this->emails()));
    }

    public function test_recovery_takes_exactly_six_clean_runs_per_level_and_a_bad_run_in_between_restarts_the_count(): void
    {
        $this->settingsState('google', 2, 0);
        $steps = [];
        for ($i = 0; $i < 6; $i++) $steps[] = $this->throttle()->run()['groups']['google']['change'];
        $this->assertSame(['none', 'none', 'none', 'none', 'none', 'up'], $steps);
        $this->assertSame(1, $this->level('google'));

        for ($i = 0; $i < 5; $i++) $this->throttle()->run();
        $this->attempts('gmail.com', 30, 30);
        $this->assertSame('down', $this->throttle()->run()['groups']['google']['change']);
        $this->db->query('DELETE FROM message_events');
        $steps = [];
        for ($i = 0; $i < 6; $i++) $steps[] = $this->throttle()->run()['groups']['google']['change'];
        $this->assertSame(['none', 'none', 'none', 'none', 'none', 'up'], $steps, 'a bad run threw away the five clean ones before it');
    }

    public function test_a_full_speed_provider_never_counts_up_past_its_clean_streak_in_a_way_that_changes_anything(): void
    {
        for ($i = 0; $i < 10; $i++) $r = $this->throttle()->run();
        $this->assertSame([0, 'none'], [$r['groups']['google']['level'], $r['groups']['google']['change']]);
    }

    public function test_a_stuck_slow_provider_at_the_bottom_with_a_bad_hour_still_resets_the_clean_count(): void
    {
        $this->settingsState('google', 3, 5);
        $this->attempts('gmail.com', 30, 30);
        $r = $this->throttle()->run()['groups']['google'];
        $this->assertSame([3, 0, 'none'], [$r['level'], $r['clean'], $r['change']]);
    }

    /** @return array<string, array{string}> */
    public static function brokenState(): array
    {
        return ['not json' => ['{{{'], 'a number' => ['7'], 'a string' => ['"x"'], 'null' => ['null'], 'empty' => [''], 'wrong fields' => ['{"level":"high"}']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenState')]
    public function test_damaged_stored_state_falls_back_to_full_speed_instead_of_failing(string $raw): void
    {
        (new Settings($this->db))->set('throttle:google', $raw);
        $this->assertSame(0, $this->level('google'));
        $this->assertSame(0, $this->throttle()->run()['groups']['google']['level']);
    }

    public function test_a_partial_state_object_fills_in_the_missing_field(): void
    {
        (new Settings($this->db))->set('throttle:google', '{"level":2}');
        $this->assertSame(2, $this->level('google'));
        (new Settings($this->db))->set('throttle:yahoo', '{"clean":4}');
        $this->assertSame(0, $this->level('yahoo'));
    }

    public function test_state_is_kept_per_group(): void
    {
        $this->attempts('yahoo.com', 30, 30);
        $this->throttle()->run();
        $this->assertSame(['google' => 0, 'microsoft' => 0, 'yahoo' => 1], $this->throttle()->levels());
    }

    // ---- alerts ----

    public function test_a_step_down_always_alerts_and_a_hold_at_a_slow_level_only_on_the_first_report(): void
    {
        $this->attempts('gmail.com', 30, 30);
        $this->throttle()->run();
        $this->now += 60;
        $this->throttle()->run();
        $mails = $this->emails();
        $this->assertCount(2, $mails, 'each step down is news, even though the state was already warning');
        $this->assertStringContainsString('30 of 30 delivery attempts to Google', $mails[0]);
        $this->assertStringContainsString('2 connections at a time', $mails[0]);
    }

    public function test_getting_back_to_full_speed_sends_one_recovery_note(): void
    {
        $this->attempts('gmail.com', 30, 30);
        $this->throttle()->run();
        $this->db->query('DELETE FROM message_events');
        for ($i = 0; $i < 6; $i++) { $this->now += 3600; $this->throttle()->run(); }
        $all = implode("\n---\n", $this->emails());
        $this->assertSame(1, substr_count($all, 'back to full speed'));
    }

    // ---- the Postfix files ----

    public function test_render_with_everything_slow_lists_each_group_once_with_its_level(): void
    {
        $this->settingsState('google', 1, 0);
        $this->settingsState('microsoft', 2, 0);
        $this->settingsState('yahoo', 3, 0);
        $text = $this->throttle()->render();
        $this->assertStringContainsString("slowgoogle unix - - n - - smtp\n", $text['conf']);
        $this->assertStringContainsString('slowgoogle_destination_concurrency_limit = 2', $text['conf']);
        $this->assertStringContainsString('slowmicrosoft_destination_concurrency_limit = 1', $text['conf']);
        $this->assertStringContainsString('slowmicrosoft_destination_rate_delay = 0s', $text['conf']);
        $this->assertStringContainsString('slowyahoo_destination_rate_delay = 300s', $text['conf']);
        foreach (['gmail.com slowgoogle:', 'googlemail.com slowgoogle:', 'outlook.com slowmicrosoft:', 'msn.com slowmicrosoft:', 'aol.com slowyahoo:'] as $line) {
            $this->assertStringContainsString("$line\n", $text['transport']);
        }
        $this->assertStringNotContainsString('every provider is at full speed', $text['transport']);
    }

    public function test_render_for_a_healthy_server_has_no_transports_and_says_so(): void
    {
        $text = $this->throttle()->render();
        $this->assertStringNotContainsString('slowgoogle', $text['conf']);
        $this->assertStringContainsString('(every provider is at full speed)', $text['transport']);
    }

    public function test_files_are_rewritten_only_when_the_text_changes(): void
    {
        $t = $this->throttle();
        $this->assertTrue($t->run()['written']);
        $this->assertFalse($t->run()['written']);
        $this->settingsState('google', 1, 0);
        $this->assertTrue($t->run()['written']);
        $this->assertSame(['apply-requested', 'kipsend-throttle.cf', 'kipsend-transport'], array_map('basename', glob($this->dir . '/*')));
    }

    public function test_one_changed_file_is_enough_to_report_a_change(): void
    {
        $t = $this->throttle();
        $t->run();
        file_put_contents($this->dir . '/kipsend-transport', 'tampered');
        $this->assertTrue($t->run()['written']);
        $this->assertStringNotContainsString('tampered', file_get_contents($this->dir . '/kipsend-transport'));
    }

    public function test_a_blank_directory_setting_writes_nothing(): void
    {
        $this->assertFalse($this->throttle('')->run()['written']);
    }

    public function test_the_folder_is_created_with_its_parents(): void
    {
        $deep = $this->spool . '/x/y';
        $this->assertTrue($this->throttle($deep)->run()['written']);
        $this->assertFileExists($deep . '/kipsend-throttle.cf');
    }

    public function test_an_uncreatable_folder_is_an_error_but_the_new_levels_are_already_saved(): void
    {
        file_put_contents($this->spool . '/blocker', 'x');
        $this->attempts('gmail.com', 30, 30);
        set_error_handler(fn() => true);
        try {
            $this->throttle($this->spool . '/blocker/postfix')->run();
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot create the Postfix fragment folder', $e->getMessage());
        } finally {
            restore_error_handler();
        }
        $this->assertSame(1, $this->level('google'));
    }

    public function test_a_file_that_cannot_be_replaced_is_an_error_and_leaves_no_temp_file(): void
    {
        mkdir($this->dir);
        mkdir($this->dir . '/kipsend-throttle.cf');
        set_error_handler(fn() => true);
        try {
            $this->throttle()->run();
            $this->fail('expected an error');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot write kipsend-throttle.cf', $e->getMessage());
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], glob($this->dir . '/*.tmp*'));
    }

    private function settingsState(string $group, int $level, int $clean): void
    {
        (new Settings($this->db))->set("throttle:$group", json_encode(['level' => $level, 'clean' => $clean]));
    }
}
