<?php // tests/Bounce/LogProcessorRelayModeTest.php
namespace App\Tests\Bounce;
use App\Mail\Bounce\LogProcessor;

final class LogProcessorRelayModeTest extends BounceTestCase
{
    private string $pid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pid = $this->message(1, 'a@dest.test');
    }

    private function relay(): LogProcessor { return new LogProcessor($this->db, $this->suppress, null, true); }

    /** @return array<string,mixed> */
    private function link(string $qid): array { return ['type' => 'link', 'qid' => $qid, 'public_id' => $this->pid, 'ts' => '2026-11-14 12:00:00']; }

    /** @return array<string,mixed> */
    private function outcome(string $qid, string $kind): array
    {
        return ['type' => 'outcome', 'qid' => $qid, 'kind' => $kind, 'dsn' => '2.0.0', 'reply' => 'ok', 'relay' => 'email-smtp.example', 'to' => 'a@dest.test', 'ts' => '2026-11-14 12:00:05'];
    }

    /** @return array<string,mixed> */
    private function provider(string $kind, string $ts, array $extra = []): array
    {
        return ['type' => 'outcome', 'public_id' => $this->pid, 'qid' => 'ses-1', 'kind' => $kind, 'to' => 'a@dest.test', 'ts' => $ts, 'provider' => true] + $extra;
    }

    private function msgStatus(): string { return $this->statusOf($this->pid); }

    private function deliveredToday(): int { return (int) ($this->db->one('SELECT COALESCE(SUM(delivered),0) AS n FROM daily_stats')['n']); }

    /** @return list<string> */
    private function webhookEventNames(): array { return array_column($this->db->all('SELECT event FROM webhook_events ORDER BY id'), 'event'); }

    public function test_relay_mode_turns_a_postfix_sent_into_accepted_without_a_delivery(): void
    {
        $this->relay()->process([$this->link('q1'), $this->outcome('q1', 'sent')]);
        $this->assertSame('accepted', $this->msgStatus());
        $this->assertSame(0, $this->deliveredToday());
        $this->assertSame([], $this->webhookEventNames());
        $this->assertSame('accepted', $this->db->one('SELECT kind FROM message_events')['kind']);
    }

    public function test_a_provider_delivery_then_finishes_the_message(): void
    {
        $p = $this->relay();
        $p->process([$this->link('q1'), $this->outcome('q1', 'sent')]);
        $p->process([$this->provider('sent', '2026-11-14 12:01:00')]);
        $this->assertSame('delivered', $this->msgStatus());
        $this->assertSame(1, $this->deliveredToday());
        $this->assertSame(['message.delivered'], $this->webhookEventNames());
    }

    public function test_postfix_only_mode_is_unchanged(): void
    {
        (new LogProcessor($this->db, $this->suppress))->process([$this->link('q1'), $this->outcome('q1', 'sent')]);
        $this->assertSame('delivered', $this->msgStatus());
        $this->assertSame(1, $this->deliveredToday());
    }

    public function test_a_late_accepted_never_downgrades_a_delivered_message(): void
    {
        $p = $this->relay();
        $p->process([$this->link('q1')]);
        $p->process([$this->provider('sent', '2026-11-14 12:01:00')]);
        $p->process([$this->outcome('q1', 'sent')]);
        $this->assertSame('delivered', $this->msgStatus());
    }

    public function test_a_late_provider_bounce_overrides_delivered(): void
    {
        $p = $this->relay();
        $p->process([$this->link('q1'), $this->outcome('q1', 'sent')]);
        $p->process([$this->provider('sent', '2026-11-14 12:01:00')]);
        $p->process([$this->provider('bounced', '2026-11-14 12:09:00', ['dsn' => '5.1.1', 'late' => true])]);
        $this->assertSame('bounced', $this->msgStatus());
    }
}
