<?php // tests/Ops/CircuitBreakerTest.php
namespace App\Tests\Ops;
use App\Ops\CircuitBreaker;

final class CircuitBreakerTest extends OpsTestCase
{
    private function breaker(array $cfg = []): CircuitBreaker
    {
        return new CircuitBreaker($this->db, $this->alerts, $cfg, fn() => $this->now);
    }

    private function domainRow(): array { return $this->db->one('SELECT * FROM domains WHERE id = 1'); }

    public function test_it_pauses_a_domain_when_the_bounce_rate_is_over_the_limit(): void
    {
        $this->traffic(100, 6); // 6 percent
        $this->breaker()->evaluate();
        $d = $this->domainRow();
        $this->assertNotNull($d['paused_at']);
        $this->assertStringContainsString('Bounce rate 6 percent is over the 5 percent limit', $d['paused_reason']);
        $this->assertSame('active', $d['status'], 'status keeps its meaning');
    }

    public function test_exactly_at_the_limit_does_not_pause_but_warns(): void
    {
        $this->traffic(100, 5);
        $this->breaker()->evaluate();
        $this->assertNull($this->domainRow()['paused_at']);
        $this->assertSame('warn', $this->db->one("SELECT state FROM alerts WHERE \"key\" = 'breaker:domain:example.com'")['state']);
        $this->assertStringContainsString('close to being paused', $this->emails()[0]);
    }

    public function test_a_tiny_sample_never_trips_it(): void
    {
        $this->traffic(40, 30); // 75 percent, but under the 50 send minimum
        $r = $this->breaker()->evaluate();
        $this->assertNull($this->domainRow()['paused_at']);
        $this->assertSame('ok', $r[0]['state']);
        $this->assertSame([], $this->emails());
    }

    public function test_complaints_over_a_tenth_of_a_percent_pause_it(): void
    {
        $this->traffic(1000, 0, 2); // 0.2 percent
        $this->breaker()->evaluate();
        $this->assertStringContainsString('complaint rate 0.2 percent', $this->domainRow()['paused_reason']);
    }

    public function test_only_address_or_reputation_bounces_count(): void
    {
        $at = $this->stamp(-600);
        for ($i = 0; $i < 100; $i++) $this->msg($at, 'failed'); // our own failures: not sent at all
        for ($i = 0; $i < 100; $i++) {
            $id = $this->msg($at);
            if ($i < 20) $this->event($id, 'bounced', '5.2.2', $at); // mailbox full: not the sender's fault
            elseif ($i < 22) $this->event($id, 'bounced', '5.7.1', $at, 'hard', 1); // reputation: counts
            elseif ($i < 23) $this->event($id, 'bounced', '4.4.1', $at, 'soft'); // soft: no
        }
        $this->breaker()->evaluate();
        $this->assertNull($this->domainRow()['paused_at'], '2 counted bounces of 100 sends is 2 percent');
    }

    public function test_the_window_is_the_larger_of_500_messages_or_24_hours(): void
    {
        // 600 old clean messages from two days ago, then 60 recent ones with 4 bounces.
        $old = $this->stamp(-2 * 86400);
        for ($i = 0; $i < 600; $i++) $this->msg($old);
        $this->traffic(60, 4); // 24h window alone: 4 of 60 = 6.7 percent
        $this->breaker()->evaluate();
        // Last 500 messages hold those 60 plus 440 clean ones, which is the larger window: 0.8 percent.
        $this->assertNull($this->domainRow()['paused_at']);
    }

    public function test_an_api_key_is_paused_on_its_own(): void
    {
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, created_at) VALUES ('shop','ks_aaaa','h','2026-01-01 00:00:00')");
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, created_at) VALUES ('calm','ks_bbbb','g','2026-01-01 00:00:00')");
        $this->traffic(100, 10, 0, 1);
        $this->traffic(100, 0, 0, 2);
        $this->breaker()->evaluate();
        $this->assertNotNull($this->db->one('SELECT paused_at FROM api_keys WHERE name = ?', ['shop'])['paused_at']);
        $this->assertNull($this->db->one('SELECT paused_at FROM api_keys WHERE name = ?', ['calm'])['paused_at']);
        $this->assertNull($this->domainRow()['paused_at'], '10 of 200 is exactly 5 percent: not over');
    }

    public function test_pausing_alerts_on_both_channels_without_secrets(): void
    {
        $this->traffic(100, 8);
        $this->breaker()->evaluate();
        $this->assertCount(1, $this->emails());
        $this->assertCount(1, $this->posts);
        $this->assertStringContainsString('kipsend resume domain example.com', $this->posts[0]['body']);
        $this->assertStringNotContainsString('ks_', $this->posts[0]['body']);
    }

    public function test_a_paused_domain_is_not_resumed_by_time_and_does_not_spam(): void
    {
        $this->traffic(100, 8);
        $b = $this->breaker();
        $b->evaluate();
        $this->now += 3600;
        $b->evaluate();
        $this->assertNotNull($this->domainRow()['paused_at']);
        $this->assertCount(1, $this->emails(), 'same state, no repeat');
    }

    public function test_resume_clears_the_pause_and_old_bounces_do_not_retrip_it(): void
    {
        $this->traffic(100, 8);
        $b = $this->breaker();
        $b->evaluate();
        $this->now += 60;
        $this->assertSame(1, $b->resume('domain', 'example.com'));
        $this->assertNull($this->domainRow()['paused_at']);
        $b->evaluate();
        $this->assertNull($this->domainRow()['paused_at'], 'only mail sent after the resume is judged');
        $this->assertStringContainsString('Recovered', (fn(array $a) => end($a))($this->emails()));
    }

    public function test_resume_of_something_not_paused_returns_zero(): void
    {
        $this->assertSame(0, $this->breaker()->resume('domain', 'example.com'));
    }
}
