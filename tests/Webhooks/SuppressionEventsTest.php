<?php // tests/Webhooks/SuppressionEventsTest.php
namespace App\Tests\Webhooks;
use App\Mail\Bounce\LogProcessor;
use App\Mail\{ApiKeys, RecipientDomains, Sendmail, SendService, Suppressions};
use App\Tests\Ops\OpsTestCase;

/** The last webhook gaps: message.suppressed at send time, suppression.removed on a delivery and on expiry. */
final class SuppressionEventsTest extends OpsTestCase
{
    /** @return list<array<string,mixed>> decoded payloads of one event type, oldest first */
    private function events(string $name): array
    {
        return array_map(fn($r) => json_decode($r['payload'], true), $this->db->all('SELECT payload FROM webhook_events WHERE event = ? ORDER BY id', [$name]));
    }

    public function test_a_suppressed_recipient_emits_message_suppressed_with_the_row_that_says_so(): void
    {
        $sup = new Suppressions($this->db);
        $sup->addPermanent('gone@dest.test', 'hard_bounce', 'bounce');
        $send = new SendService($this->db, $sup, new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'),
            new RecipientDomains($this->db, fn(string $d, string $t): ?array => $t === 'MX' ? ['mx.' . $d] : []));
        (new ApiKeys($this->db))->create('k', null, 50);
        $key = $this->db->one('SELECT * FROM api_keys WHERE name = ?', ['k']);

        $out = $send->send($key, ['from' => 'hi@example.com', 'to' => ['gone@dest.test', 'ok@dest.test'], 'subject' => 'S', 'text' => 'T']);

        $this->assertSame(['suppressed', 'queued'], array_column($out['messages'], 'status'));
        $ev = $this->events('message.suppressed');
        $this->assertCount(1, $ev);
        $this->assertSame(['gone@dest.test', 'hard_bounce', 'example.com', $out['messages'][0]['id']], [$ev[0]['data']['to'], $ev[0]['data']['reason'], $ev[0]['data']['domain'], $ev[0]['data']['message_id']]);
        $this->assertSame($out['messages'][0]['id'], $this->db->one("SELECT message_public_id p FROM webhook_events WHERE event = 'message.suppressed'")['p']);
    }

    public function test_message_suppressed_is_a_subscribable_event(): void
    {
        $this->assertContains('message.suppressed', \App\Webhooks\Emitter::EVENTS);
    }

    public function test_a_delivery_that_lifts_a_soft_suppression_emits_suppression_removed_once(): void
    {
        $sup = new Suppressions($this->db);
        $sup->addTemporary('a@dest.test', 'soft_bounce', 'bounce', null, 'streak', 30);
        $id = $this->msg($this->stamp(-600), 'queued');
        $pid = $this->db->one('SELECT public_id FROM messages WHERE id = ?', [$id])['public_id'];
        $proc = new LogProcessor($this->db, $sup);
        $deliver = fn(string $qid) => $proc->process([['type' => 'outcome', 'qid' => $qid, 'kind' => 'sent', 'to' => null, 'orig_to' => null,
            'dsn' => '2.0.0', 'reply' => 'ok', 'relay' => null, 'ts' => $this->stamp(), 'public_id' => $pid]]);

        $deliver('QA');
        $ev = $this->events('suppression.removed');
        $this->assertCount(1, $ev);
        $this->assertSame(['a@dest.test', 'soft_bounce', 'delivery'], [$ev[0]['data']['email'], $ev[0]['data']['reason'], $ev[0]['data']['source']]);
        $this->assertSame([], $sup->among(['a@dest.test']));

        $deliver('QB');   // nothing left to lift, nothing to announce
        $this->assertCount(1, $this->events('suppression.removed'));
    }

    public function test_a_delivery_does_not_announce_when_no_suppression_existed_or_a_hard_one_stays(): void
    {
        $sup = new Suppressions($this->db);
        $sup->addPermanent('a@dest.test', 'hard_bounce', 'bounce');
        $id = $this->msg($this->stamp(-600), 'queued');
        $pid = $this->db->one('SELECT public_id FROM messages WHERE id = ?', [$id])['public_id'];
        (new LogProcessor($this->db, $sup))->process([['type' => 'outcome', 'qid' => 'QA', 'kind' => 'sent', 'to' => null, 'orig_to' => null,
            'dsn' => '2.0.0', 'reply' => 'ok', 'relay' => null, 'ts' => $this->stamp(), 'public_id' => $pid]]);
        $this->assertSame([], $this->events('suppression.removed'));
        $this->assertSame(['a@dest.test' => 'hard_bounce'], $sup->among(['a@dest.test']));
    }

    public function test_purging_expired_rows_emits_suppression_removed_for_each(): void
    {
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at, expires_at) VALUES ('old1@dest.test','soft_bounce','bounce','2026-01-01 00:00:00','2026-02-01 00:00:00')");
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at, expires_at) VALUES ('old2@dest.test','soft_bounce','bounce','2026-01-01 00:00:00','2026-02-01 00:00:00')");
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at, expires_at) VALUES ('live@dest.test','soft_bounce','bounce','2026-01-01 00:00:00','2999-01-01 00:00:00')");
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('perm@dest.test','hard_bounce','bounce','2026-01-01 00:00:00')");

        $this->assertSame(2, (new Suppressions($this->db))->purgeExpired());

        $ev = $this->events('suppression.removed');
        $this->assertSame(['old1@dest.test', 'old2@dest.test'], array_column(array_column($ev, 'data'), 'email'));
        $this->assertSame(['expired', 'expired'], array_column(array_column($ev, 'data'), 'source'));
        $this->assertSame(0, (new Suppressions($this->db))->purgeExpired());
        $this->assertCount(2, $this->events('suppression.removed'));
    }
}
