<?php // tests/Webhooks/EmitTest.php
namespace App\Tests\Webhooks;
use App\Mail\Bounce\{DsnIngest, LogParser, LogProcessor};
use App\Mail\Suppressions;

final class EmitTest extends WebhookTestCase
{
    private LogProcessor $processor;
    private LogParser $parser;
    private Suppressions $suppress;

    protected function setUp(): void
    {
        parent::setUp();
        $this->suppress = new Suppressions($this->db);
        $this->processor = new LogProcessor($this->db, $this->suppress);
        $this->parser = new LogParser(strtotime('2026-11-08 00:00:00 UTC'));
    }

    private static function pid(int $n): string { return sprintf('msg_%024d', $n); }

    /** @param list<string> $lines */
    private function feed(array $lines, ?array $offset = null): array
    {
        $events = [];
        foreach ($lines as $l) array_push($events, ...$this->parser->parse($l));
        return $this->processor->process($events, $offset);
    }

    private static function qmgr(string $qid, string $pid): string
    {
        return "Nov  7 09:00:00 mail1 postfix/qmgr[1]: $qid: from=<bounce+$pid@bounces.example.com>, size=1000, nrcpt=1 (queue active)";
    }

    private static function smtp(string $qid, string $to, string $dsn, string $status, string $reply, string $ts = 'Nov  7 09:00:01'): string
    {
        return "$ts mail1 postfix/smtp[2]: $qid: to=<$to>, relay=mx.dest.test[192.0.2.1]:25, delay=1, delays=0.1/0/0.5/0.4, dsn=$dsn, status=$status ($reply)";
    }

    /** @return list<array<string,mixed>> decoded payloads, oldest first */
    private function payloads(): array
    {
        return array_map(fn ($r) => json_decode($r['payload'], true), $this->db->all('SELECT payload FROM webhook_events ORDER BY id'));
    }

    private function names(): array { return array_column($this->payloads(), 'event'); }

    public function test_a_rolled_back_transaction_leaves_no_event(): void
    {
        $this->db->begin();
        $this->emitDelivered();
        $this->assertSame(1, $this->rowCount('webhook_events'));
        $this->db->rollBack();
        $this->assertSame(0, $this->rowCount('webhook_events'));
    }

    public function test_a_failed_log_batch_rolls_back_its_events_with_everything_else(): void
    {
        $pid = $this->seedPid(1, 'a@dest.test');
        try {
            // The offset row violates a NOT NULL column, so the batch fails after the events were written.
            $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'a@dest.test', '2.0.0', 'sent', '250 OK')], ['path' => 'p', 'inode' => null, 'offset' => 1]);
            $this->fail('the batch should have thrown');
        } catch (\PDOException) {
        }
        $this->assertSame(0, $this->rowCount('webhook_events'));
        $this->assertSame(0, $this->rowCount('message_events'));
        $this->assertSame('queued', $this->db->one('SELECT status FROM messages')['status']);

        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'a@dest.test', '2.0.0', 'sent', '250 OK')]);
        $this->assertSame(['message.delivered'], $this->names(), 'the retried batch commits state and event together');
    }

    private function seedPid(int $n, string $to, string $status = 'queued'): string
    {
        $pid = self::pid($n);
        $this->seedMessage($pid, $to, $status);
        return $pid;
    }

    public function test_delivered_carries_the_outcome_but_never_the_subject(): void
    {
        $pid = $this->seedPid(1, 'Alice@Dest.test');
        $this->db->query("UPDATE messages SET subject = 'Your secret invoice'");
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'alice@dest.test', '2.0.0', 'sent', '250 2.0.0 OK queued')]);
        $this->assertSame(['message.delivered'], $this->names());
        $p = $this->payloads()[0];
        $this->assertSame(['id', 'event', 'created_at', 'data'], array_keys($p));
        $this->assertSame([$pid, 'alice@dest.test', 'example.com', '2.0.0', '250 2.0.0 OK queued', 'none', 'mx.dest.test'],
            [$p['data']['message_id'], $p['data']['to'], $p['data']['domain'], $p['data']['dsn'], $p['data']['smtp_reply'], $p['data']['type'], $p['data']['relay']]);
        $raw = $this->db->one('SELECT payload FROM webhook_events')['payload'];
        $this->assertStringNotContainsString('secret invoice', $raw);
        $this->assertStringNotContainsString('subject', $raw);
        $this->assertSame($pid, $this->db->one('SELECT message_public_id FROM webhook_events')['message_public_id']);
    }

    public function test_a_hard_bounce_emits_bounced_with_the_full_reply_and_a_suppression(): void
    {
        $pid = $this->seedPid(1, 'ghost@dest.test');
        $reply = 'host mx.dest.test said: 550 5.1.1 <ghost@dest.test>: Recipient address rejected: User unknown';
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'ghost@dest.test', '5.1.1', 'bounced', $reply)]);
        $this->assertSame(['message.bounced', 'suppression.added'], $this->names());
        $d = $this->payloads()[0]['data'];
        $this->assertSame(['5.1.1', 'hard', 'mx.dest.test'], [$d['dsn'], $d['type'], $d['relay']]);
        $this->assertStringContainsString('User unknown', $d['smtp_reply']);
        $s = $this->payloads()[1]['data'];
        $this->assertSame(['ghost@dest.test', 'hard_bounce', 'bounce', 'example.com'], [$s['email'], $s['reason'], $s['source'], $s['domain']]);
        $this->assertSame($reply, $s['detail']);
    }

    public function test_a_second_hard_bounce_for_the_same_address_announces_no_second_suppression(): void
    {
        foreach ([1, 2] as $i) {
            $pid = $this->seedPid($i, 'ghost@dest.test');
            $this->feed([self::qmgr("Q0000000$i", $pid), self::smtp("Q0000000$i", 'ghost@dest.test', '5.1.1', 'bounced', 'User unknown')]);
        }
        $this->assertSame(['message.bounced', 'suppression.added', 'message.bounced'], $this->names());
    }

    public function test_a_soft_failure_is_deferred_and_a_repeat_of_the_same_line_emits_nothing_new(): void
    {
        $pid = $this->seedPid(1, 'a@dest.test');
        $lines = [self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'a@dest.test', '4.7.0', 'deferred', 'rate limited')];
        $this->feed($lines);
        $this->feed($lines);
        $this->assertSame(['message.deferred'], $this->names());
        $this->assertSame('soft', $this->payloads()[0]['data']['type']);
    }

    public function test_expiry_emits_message_expired(): void
    {
        $pid = $this->seedPid(1, 'a@dest.test');
        $this->feed([self::qmgr('Q00000001', $pid),
            'Nov  7 21:40:00 mail1 postfix/qmgr[1]: Q00000001: from=<bounce+' . $pid . '@bounces.example.com>, status=expired, returned to sender']);
        $this->assertSame(['message.expired'], $this->names());
    }

    public function test_a_late_bounce_by_mail_emits_bounced_and_suppression_added(): void
    {
        $pid = $this->seedPid(1, 'ghost@dest.test', 'delivered');
        $raw = str_replace(['{{PID}}', '{{TO}}', '{{RCPT}}'], [$pid, 'ghost@dest.test', 'ghost@dest.test'], file_get_contents(__DIR__ . '/../fixtures/dsn-user-unknown.eml'));
        $this->assertSame('recorded', (new DsnIngest($this->db, $this->processor))->handle($raw, "bounce+$pid@bounces.example.com"));
        $this->assertSame(['message.bounced', 'suppression.added'], $this->names());
        $d = $this->payloads()[0]['data'];
        $this->assertSame(['5.1.1', 'hard'], [$d['dsn'], $d['type']]);
        $this->assertStringContainsString('550 5.1.1', $d['smtp_reply']);
    }

    public function test_an_abuse_report_emits_complained_and_suppression_added_once(): void
    {
        $pid = $this->seedPid(1, 'grumpy@yahoo.test', 'delivered');
        $raw = str_replace(['{{PID}}', '{{TO}}', '{{RCPT}}'], [$pid, 'grumpy@yahoo.test', 'grumpy@yahoo.test'], file_get_contents(__DIR__ . '/../fixtures/arf-abuse.eml'));
        $ingest = new DsnIngest($this->db, $this->processor);
        $ingest->handle($raw, 'complaints@bounces.example.com');
        $ingest->handle($raw, 'complaints@bounces.example.com');
        $this->assertSame(['message.complained', 'suppression.added'], $this->names());
        $this->assertSame('complaint', $this->payloads()[1]['data']['reason']);
    }

    public function test_a_soft_streak_suppression_emits_suppression_added_without_a_domain(): void
    {
        foreach ([1, 2, 3, 4, 5] as $i) {
            $pid = $this->seedPid($i, 'slow@dest.test');
            $ts = sprintf('2026-11-%02dT10:00:00+00:00', $i);
            $this->feed([self::qmgr("Q0000000$i", $pid), self::smtp("Q0000000$i", 'slow@dest.test', '4.4.1', 'deferred', 'timed out', $ts)]);
        }
        $names = $this->names();
        $this->assertSame(5, count(array_keys($names, 'message.deferred', true)));
        $this->assertSame(1, count(array_keys($names, 'suppression.added', true)));
        $added = $this->payloads()[array_search('suppression.added', $names, true)];
        $this->assertSame('soft_bounce', $added['data']['reason']);
        $this->assertArrayNotHasKey('domain', $added['data']);
    }

    public function test_removing_a_suppression_from_the_dashboard_emits_only_when_something_was_removed(): void
    {
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('keep@x.test','manual','dashboard','2026-11-01 00:00:00')");
        $this->admin->postWithToken('/suppressions/remove', ['email' => 'nobody@x.test']);
        $this->assertSame(0, $this->rowCount('webhook_events'));
        $this->admin->postWithToken('/suppressions/remove', ['email' => 'Keep@x.test']);
        $this->assertSame(['suppression.removed'], $this->names());
        $this->assertSame(0, $this->rowCount('suppressions'));
        $this->assertSame('manual', $this->payloads()[0]['data']['reason']);
    }

    public function test_events_flow_end_to_end_to_a_subscribed_webhook(): void
    {
        $this->hook(['message.bounced']);
        $pid = $this->seedPid(1, 'ghost@dest.test');
        $this->feed([self::qmgr('Q00000001', $pid), self::smtp('Q00000001', 'ghost@dest.test', '5.1.1', 'bounced', '550 5.1.1 unknown')]);
        $this->dispatcher->tick(1_800_000_000);
        $this->assertCount(1, $this->sent);
        $this->assertSame('message.bounced', $this->header($this->sent[0], 'X-Kipsend-Event'));
    }
}
