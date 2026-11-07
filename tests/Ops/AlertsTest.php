<?php // tests/Ops/AlertsTest.php
namespace App\Tests\Ops;
use App\Mail\Sendmail;
use App\Ops\Alerts;

final class AlertsTest extends OpsTestCase
{
    public function test_a_first_ok_is_silent(): void
    {
        $this->assertFalse($this->alerts->report('x', Alerts::OK, 'Thing'));
        $this->assertSame([], $this->emails());
    }

    public function test_a_failure_notifies_once_and_repeats_stay_quiet(): void
    {
        $this->assertTrue($this->alerts->report('x', Alerts::FAIL, 'Thing broke', 'details here'));
        for ($i = 0; $i < 5; $i++) {
            $this->now += 3600;
            $this->assertFalse($this->alerts->report('x', Alerts::FAIL, 'Thing broke', 'details here'));
        }
        $this->assertCount(1, $this->emails());
        $this->assertCount(1, $this->posts);
    }

    public function test_a_reminder_goes_out_after_24_hours_of_still_failing(): void
    {
        $this->alerts->report('x', Alerts::FAIL, 'Thing broke', 'details');
        $this->now += 86400 - 1;
        $this->assertFalse($this->alerts->report('x', Alerts::FAIL, 'Thing broke', 'details'));
        $this->now += 2;
        $this->assertTrue($this->alerts->report('x', Alerts::FAIL, 'Thing broke', 'details'));
        $this->assertStringContainsString('Reminder', $this->emails()[1]);
        $this->assertStringNotContainsString('Reminder', $this->emails()[0]);
    }

    public function test_returning_to_ok_sends_a_recovered_note_once(): void
    {
        $this->alerts->report('x', Alerts::FAIL, 'Thing broke', 'details');
        $this->now += 600;
        $this->assertTrue($this->alerts->report('x', Alerts::OK, 'Thing broke'));
        $this->assertFalse($this->alerts->report('x', Alerts::OK, 'Thing broke'));
        $this->assertCount(2, $this->emails());
        $this->assertStringContainsString('Recovered', $this->emails()[1]);
        $this->assertSame([], $this->alerts->open());
    }

    public function test_warn_then_fail_is_a_change_and_notifies_again(): void
    {
        $this->alerts->report('x', Alerts::WARN, 'Close', 'a');
        $this->assertTrue($this->alerts->report('x', Alerts::FAIL, 'Over', 'b'));
        $this->assertCount(2, $this->emails());
        $this->assertSame('x', $this->alerts->open()[0]['key']);
    }

    public function test_since_keeps_the_time_the_state_began(): void
    {
        $this->alerts->report('x', Alerts::FAIL, 'T', 'd');
        $began = $this->db->one('SELECT since FROM alerts')['since'];
        $this->now += 7200;
        $this->alerts->report('x', Alerts::FAIL, 'T', 'd');
        $this->assertSame($began, $this->db->one('SELECT since FROM alerts')['since']);
    }

    public function test_when_no_channel_delivers_it_tries_again_next_run(): void
    {
        $this->webhookFails = true;
        $broken = new Sendmail('/nonexistent/sendmail');
        $alerts = new Alerts($this->db, $this->makeNotifier($broken), fn() => $this->now);
        $this->assertFalse($alerts->report('x', Alerts::FAIL, 'T', 'd'));
        $this->assertNull($this->db->one('SELECT last_notified_at FROM alerts')['last_notified_at']);
        $this->webhookFails = false;
        $this->now += 3600;
        $this->assertTrue($alerts->report('x', Alerts::FAIL, 'T', 'd'));
    }

    public function test_a_recovery_that_cannot_be_sent_stays_pending_and_goes_out_next_run(): void
    {
        $this->alerts->report('x', Alerts::FAIL, 'T', 'd');
        $this->webhookFails = true;
        $broken = new Alerts($this->db, $this->makeNotifier(new Sendmail('/nonexistent/sendmail')), fn() => $this->now);
        $this->now += 600;
        $this->assertFalse($broken->report('x', Alerts::OK, 'T'));
        $this->assertSame('fail', $this->db->one('SELECT state FROM alerts')['state'], 'still failing on record until the recovery is told');
        $this->webhookFails = false;
        $this->now += 600;
        $this->assertTrue($this->alerts->report('x', Alerts::OK, 'T'));
        $this->assertStringContainsString('Recovered', $this->emails()[1]);
        $this->assertSame([], $this->alerts->open());
        $this->assertFalse($this->alerts->report('x', Alerts::OK, 'T'));
    }
}
