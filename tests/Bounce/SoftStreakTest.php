<?php // tests/Bounce/SoftStreakTest.php
namespace App\Tests\Bounce;

final class SoftStreakTest extends BounceTestCase
{
    private const TO = 'slow@dest.test';
    private int $n = 0;

    private function iso(string $when): string { return str_replace(' ', 'T', $when) . '+00:00'; }

    /** Records one delivery attempt to the same address at the given UTC time. */
    private function attempt(string $when, string $kind = 'deferred', string $dsn = '4.4.1'): string
    {
        $pid = $this->message(++$this->n, self::TO);
        $qid = sprintf('Q%08d', $this->n);
        $ts = $this->iso($when);
        $this->feed([self::qmgr($qid, $pid, $ts), self::smtp($qid, self::TO, $dsn, $kind, $kind === 'sent' ? 'ok' : 'Connection timed out', $ts)]);
        return $pid;
    }

    private function reason(): ?string { return $this->suppress->among([self::TO])[self::TO] ?? null; }

    public function test_five_soft_failures_over_several_days_suppress_with_a_30_day_expiry(): void
    {
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04'] as $d) {
            $this->attempt("$d 10:00:00");
            $this->assertNull($this->reason());
        }
        $this->attempt('2026-11-05 10:00:00');
        $this->assertSame('soft_bounce', $this->reason());
        $days = (strtotime($this->db->one('SELECT expires_at FROM suppressions')['expires_at'] . ' UTC') - time()) / 86400;
        $this->assertEqualsWithDelta(30, $days, 0.1);
    }

    public function test_five_soft_failures_inside_one_day_do_not_suppress(): void
    {
        foreach (['01:00', '05:00', '09:00', '13:00', '17:00', '21:00'] as $t) $this->attempt("2026-11-05 $t:00");
        $this->assertNull($this->reason());
    }

    public function test_the_three_day_span_is_inclusive_at_exactly_72_hours(): void
    {
        foreach (['2026-11-01 10:00:00', '2026-11-01 12:00:00', '2026-11-02 10:00:00', '2026-11-03 10:00:00'] as $w) $this->attempt($w);
        $this->attempt('2026-11-04 09:59:59');
        $this->assertNull($this->reason(), 'one second short of 72 hours');
        $this->attempt('2026-11-04 10:00:00');
        $this->assertSame('soft_bounce', $this->reason());
    }

    public function test_deferrals_that_blame_our_reputation_never_count_against_the_address(): void
    {
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $d) {
            $this->attempt("$d 10:00:00", 'deferred', '4.7.28');
        }
        $this->assertNull($this->reason(), 'a provider throttling our IP is not the recipient\'s fault');
    }

    public function test_temporary_failures_reported_as_bounces_count_too(): void
    {
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04'] as $d) $this->attempt("$d 10:00:00", 'bounced', '4.2.2');
        $this->assertNull($this->reason());
        $this->attempt('2026-11-05 10:00:00', 'bounced', '4.2.2');
        $this->assertSame('soft_bounce', $this->reason());
    }

    public function test_temporary_bounces_that_blame_our_reputation_never_count(): void
    {
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $d) {
            $this->attempt("$d 10:00:00", 'bounced', '4.7.28');
        }
        $this->assertNull($this->reason());
    }

    public function test_four_failures_spread_over_many_days_do_not_suppress(): void
    {
        foreach (['2026-10-01', '2026-10-10', '2026-10-20', '2026-10-30'] as $d) $this->attempt("$d 10:00:00");
        $this->assertNull($this->reason());
    }

    public function test_a_success_in_between_resets_the_streak(): void
    {
        foreach (['2026-11-01', '2026-11-02', '2026-11-03'] as $d) $this->attempt("$d 10:00:00");
        $this->attempt('2026-11-03 12:00:00', 'sent', '2.0.0');
        foreach (['2026-11-04', '2026-11-05', '2026-11-06', '2026-11-07'] as $d) $this->attempt("$d 10:00:00");
        $this->assertNull($this->reason(), 'only four since the delivery');
        $this->attempt('2026-11-08 10:00:00');
        $this->assertSame('soft_bounce', $this->reason());
    }

    public function test_a_later_success_removes_a_soft_suppression(): void
    {
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'] as $d) $this->attempt("$d 10:00:00");
        $this->assertSame('soft_bounce', $this->reason());
        $this->attempt('2026-11-06 10:00:00', 'sent', '2.0.0');
        $this->assertNull($this->reason());
        $this->assertSame(0, $this->rows('suppressions'));
    }

    public function test_a_success_never_removes_a_hard_suppression(): void
    {
        $this->suppress->add(self::TO, 'hard_bounce', 'bounce');
        $this->attempt('2026-11-06 10:00:00', 'sent', '2.0.0');
        $this->assertSame('hard_bounce', $this->reason());
    }

    public function test_expired_messages_count_as_soft_failures(): void
    {
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04'] as $d) $this->attempt("$d 10:00:00");
        $pid = $this->message(++$this->n, self::TO);
        $this->feed([
            self::qmgr('QEXPIRED1', $pid, $this->iso('2026-11-05 10:00:00')),
            $this->iso('2026-11-05 10:00:01') . ' mail1 postfix/qmgr[1]: QEXPIRED1: from=<bounce+' . $pid . '@bounces.example.com>, status=expired, returned to sender',
        ]);
        $this->assertSame('soft_bounce', $this->reason());
    }

    public function test_soft_rule_never_overwrites_a_live_hard_suppression(): void
    {
        $this->suppress->add(self::TO, 'hard_bounce', 'bounce');
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'] as $d) $this->attempt("$d 10:00:00");
        $this->assertSame('hard_bounce', $this->reason());
        $this->assertNull($this->db->one('SELECT expires_at FROM suppressions')['expires_at']);
    }

    public function test_a_hard_bounce_replaces_a_soft_suppression_and_never_expires(): void
    {
        foreach (['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'] as $d) $this->attempt("$d 10:00:00");
        $pid = $this->message(++$this->n, self::TO);
        $this->feed([self::qmgr('QHARD0001', $pid), self::smtp('QHARD0001', self::TO, '5.1.1', 'bounced', 'no such user')]);
        $this->assertSame('hard_bounce', $this->reason());
        $this->assertNull($this->db->one('SELECT expires_at FROM suppressions')['expires_at']);
    }

    public function test_soft_suppressions_lapse_but_hard_ones_do_not(): void
    {
        $this->suppress->addTemporary('soft@dest.test', 'soft_bounce', 'bounce');
        $this->suppress->addPermanent('hard@dest.test', 'hard_bounce', 'bounce');
        $this->assertCount(2, $this->suppress->among(['soft@dest.test', 'hard@dest.test']));
        $this->db->query("UPDATE suppressions SET expires_at = '2020-01-01 00:00:00' WHERE email = 'soft@dest.test'");
        $this->assertSame(['hard@dest.test' => 'hard_bounce'], $this->suppress->among(['soft@dest.test', 'hard@dest.test']));
        $this->assertSame(1, $this->suppress->purgeExpired());
        $this->assertSame(1, $this->rows('suppressions'));
    }

    public function test_a_lapsed_soft_suppression_can_be_replaced_by_a_new_one_but_a_live_one_cannot(): void
    {
        $this->suppress->addTemporary('a@dest.test', 'soft_bounce', 'bounce', null, 'first');
        $this->suppress->addTemporary('a@dest.test', 'soft_bounce', 'bounce', null, 'second');
        $this->assertSame('first', $this->db->one('SELECT detail FROM suppressions')['detail']);
        $this->db->query("UPDATE suppressions SET expires_at = '2020-01-01 00:00:00'");
        $this->suppress->addTemporary('a@dest.test', 'soft_bounce', 'bounce', null, 'third');
        $this->assertSame('third', $this->db->one('SELECT detail FROM suppressions')['detail']);
    }

    public function test_permanent_add_does_not_downgrade_a_complaint(): void
    {
        $this->suppress->add('a@dest.test', 'complaint', 'arf');
        $this->suppress->addPermanent('a@dest.test', 'hard_bounce', 'bounce');
        $this->assertSame('complaint', $this->db->one('SELECT reason FROM suppressions')['reason']);
    }
}
