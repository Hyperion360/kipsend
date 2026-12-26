<?php // tests/Webhooks/DispatcherTest.php
namespace App\Tests\Webhooks;
use App\Webhooks\Dispatcher;

final class DispatcherTest extends WebhookTestCase
{
    private const NOW = 1_800_000_000;

    public function test_the_request_is_signed_with_the_documented_algorithm(): void
    {
        $h = $this->hook();
        $this->emitDelivered();
        $this->dispatcher->tick(self::NOW);

        $this->assertCount(1, $this->sent);
        $r = $this->sent[0];
        $this->assertSame('https://hooks.example.org/in', $r['url']);
        $this->assertSame('application/json', $this->header($r, 'Content-Type'));
        $this->assertSame('message.delivered', $this->header($r, 'X-Kipsend-Event'));
        $this->assertSame((string) $this->deliveries()[0]['id'], $this->header($r, 'X-Kipsend-Delivery'));
        $ts = $this->header($r, 'X-Kipsend-Timestamp');
        $this->assertSame((string) self::NOW, $ts);

        // What a receiver does: HMAC-SHA256 of "<timestamp>.<raw body>" keyed with the secret.
        $expected = 'sha256=' . hash_hmac('sha256', $ts . '.' . $r['body'], $h['secret']);
        $this->assertTrue(hash_equals($expected, (string) $this->header($r, 'X-Kipsend-Signature')));
        $this->assertNotSame($expected, 'sha256=' . hash_hmac('sha256', $ts . '.' . $r['body'], 'whsec_wrong'));

        $body = json_decode($r['body'], true);
        $this->assertSame(['id', 'event', 'created_at', 'data'], array_keys($body));
        $this->assertMatchesRegularExpression('/^evt_[0-9a-f]{24}$/', $body['id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $body['created_at']);
        $this->assertSame('example.com', $body['data']['domain']);
        $this->assertSame(10, $r['timeout']);
        $this->assertSame('93.184.216.34', $r['ip'], 'the request is pinned to the address the guard approved');
    }

    /** @return array<string, array{string}> */
    public static function changesWhileFanningOut(): array
    {
        return ['switched off' => ['off'], 'deleted' => ['delete']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changesWhileFanningOut')]
    public function test_nothing_is_queued_for_an_endpoint_changed_just_before_the_write_lock(string $change): void
    {
        $h = $this->hook();
        $this->emitDelivered();
        $done = false;
        // Runs when the dispatcher takes the write lock, as if the dashboard had got there first.
        $this->db->onQuery(function (string $sql) use (&$done, $h, $change) {
            if ($done || $sql !== 'DELETE FROM settings WHERE 0') return;
            $done = true;
            $change === 'off' ? $this->registry->setActive($h['id'], false) : $this->registry->delete($h['id']);
        });
        $this->dispatcher->fanOut(self::NOW);

        $this->assertTrue($done);
        $this->assertSame([], $this->deliveries());
    }

    public function test_a_2xx_answer_is_delivered_and_not_retried(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 204, 'body' => '', 'error' => null]];
        $this->dispatcher->tick(self::NOW);
        $this->dispatcher->tick(self::NOW + 100000);
        $rows = $this->deliveries();
        $this->assertCount(1, $rows);
        $this->assertSame(['delivered', 204, 1], [$rows[0]['state'], (int) $rows[0]['status_code'], (int) $rows[0]['attempt']]);
        $this->assertNull($rows[0]['error']);
        $this->assertCount(1, $this->sent);
    }

    public function test_a_long_reply_is_cut_to_500_characters(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 200, 'body' => str_repeat("é\n", 900), 'error' => null]];
        $this->dispatcher->tick(self::NOW);
        $this->assertSame(500, mb_strlen($this->deliveries()[0]['response_excerpt']));
    }

    public function test_a_5xx_answer_schedules_a_retry_in_one_minute(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 503, 'body' => 'down for maintenance', 'error' => null]];
        $this->dispatcher->tick(self::NOW);
        $rows = $this->deliveries();
        $this->assertSame(['failed', 503, 'down for maintenance'], [$rows[0]['state'], (int) $rows[0]['status_code'], $rows[0]['response_excerpt']]);
        $this->assertStringContainsString('HTTP 503', $rows[0]['error']);
        $this->assertSame(['pending', 2, gmdate('Y-m-d H:i:s', self::NOW + 60)], [$rows[1]['state'], (int) $rows[1]['attempt'], $rows[1]['next_attempt_at']]);

        $this->dispatcher->tick(self::NOW + 59);
        $this->assertCount(1, $this->sent, 'not due yet');
        $this->dispatcher->tick(self::NOW + 60);
        $this->assertCount(2, $this->sent);
        $this->assertSame('delivered', $this->deliveries()[1]['state'], 'the retry succeeded');
    }

    public function test_a_timeout_is_retried(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 0, 'body' => '', 'error' => 'Timed out after 10s.']];
        $this->dispatcher->tick(self::NOW);
        $rows = $this->deliveries();
        $this->assertSame('failed', $rows[0]['state']);
        $this->assertNull($rows[0]['status_code']);
        $this->assertSame('Timed out after 10s.', $rows[0]['error']);
        $this->assertSame('pending', $rows[1]['state']);
    }

    public function test_a_redirect_is_a_failure_and_is_not_followed(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 302, 'body' => '', 'error' => null]];
        $this->dispatcher->tick(self::NOW);
        $this->assertSame('failed', $this->deliveries()[0]['state']);
        $this->assertCount(1, $this->sent);
    }

    public function test_the_full_schedule_is_1m_5m_30m_2h_6h_then_dead_after_six_attempts(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = array_fill(0, 10, ['status' => 500, 'body' => '', 'error' => null]);
        $now = self::NOW;
        $this->dispatcher->tick($now);
        foreach ([60, 300, 1800, 7200, 21600] as $i => $wait) {
            $pending = $this->db->one("SELECT * FROM webhook_deliveries WHERE state = 'pending'");
            $this->assertSame($i + 2, (int) $pending['attempt']);
            $this->assertSame(gmdate('Y-m-d H:i:s', $now + $wait), $pending['next_attempt_at'], "wait before attempt " . ($i + 2));
            $now += $wait;
            $this->dispatcher->tick($now);
        }
        $this->assertSame(['failed', 'failed', 'failed', 'failed', 'failed', 'dead'], array_column($this->deliveries(), 'state'));
        $this->assertCount(6, $this->sent);
        $this->dispatcher->tick($now + 10_000_000);
        $this->assertCount(6, $this->sent, 'a dead delivery is never sent again');
        $this->assertCount(6, $this->deliveries());
    }

    public function test_a_throwing_client_counts_as_a_failed_attempt(): void
    {
        $d = new Dispatcher($this->db, $this->guard, function (): array { throw new \RuntimeException('socket exploded'); });
        $this->hook();
        $this->emitDelivered();
        $d->tick(self::NOW);
        $this->assertStringContainsString('socket exploded', $this->deliveries()[0]['error']);
        $this->assertSame('failed', $this->deliveries()[0]['state']);
    }

    public function test_only_matching_active_webhooks_get_a_delivery(): void
    {
        $this->hook(['message.delivered'], null, 'https://hooks.example.org/a');
        $this->hook(['message.bounced'], null, 'https://hooks.example.org/b');
        $this->hook(['message.delivered'], 2, 'https://hooks.example.org/c');
        $off = $this->hook(['message.delivered'], null, 'https://hooks.example.org/d');
        $this->registry->setActive($off['id'], false);
        $this->emitDelivered();
        $this->dispatcher->tick(self::NOW);
        $this->assertSame(['https://hooks.example.org/a'], array_column($this->sent, 'url'), 'wrong event, wrong domain and switched-off hooks are skipped');
        $this->assertCount(1, $this->deliveries());
    }

    public function test_switching_a_webhook_off_cancels_its_waiting_deliveries(): void
    {
        $h = $this->hook();
        $other = $this->hook(['message.delivered'], null, 'https://hooks.example.org/other');
        $this->emitDelivered();
        $this->dispatcher->fanOut(self::NOW);
        $this->answers = [['status' => 500, 'body' => '', 'error' => null]];
        $this->dispatcher->deliverDue(1, self::NOW);
        $this->assertCount(1, $this->db->all("SELECT id FROM webhook_deliveries WHERE webhook_id = ? AND state = 'pending'", [$h['id']]));

        $this->registry->setActive($h['id'], false);

        $this->assertSame([], $this->db->all("SELECT id FROM webhook_deliveries WHERE webhook_id = ? AND state = 'pending'", [$h['id']]), 'nothing waits to retry');
        $this->assertCount(1, $this->db->all("SELECT id FROM webhook_deliveries WHERE webhook_id = ? AND state = 'cancelled'", [$h['id']]));
        $this->assertCount(1, $this->db->all("SELECT id FROM webhook_deliveries WHERE webhook_id = ? AND state = 'pending'", [$other['id']]), 'other endpoints are untouched');

        // Switching it back on must not resurrect the old retries.
        $this->registry->setActive($h['id'], true);
        $this->sent = [];
        $this->dispatcher->tick(self::NOW + 86400);
        $this->assertSame(['https://hooks.example.org/other'], array_column($this->sent, 'url'));
    }

    public function test_a_domain_filter_matches_only_that_domain(): void
    {
        $this->hook(['message.delivered'], 2);
        $this->emitDelivered('msg_000000000000000000000001', 1);
        $this->emitDelivered('msg_000000000000000000000002', 2);
        $this->dispatcher->tick(self::NOW);
        $this->assertCount(1, $this->sent);
        $this->assertSame('msg_000000000000000000000002', json_decode($this->sent[0]['body'], true)['data']['message_id']);
        $this->assertSame('newsletter.test', json_decode($this->sent[0]['body'], true)['data']['domain']);
    }

    public function test_a_new_webhook_does_not_receive_older_events(): void
    {
        $this->emitDelivered('msg_000000000000000000000001');
        $this->hook();
        $this->emitDelivered('msg_000000000000000000000002');
        $this->dispatcher->tick(self::NOW);
        $this->assertCount(1, $this->sent);
        $this->assertSame('msg_000000000000000000000002', json_decode($this->sent[0]['body'], true)['data']['message_id']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM webhook_events WHERE fanned_out_at IS NULL')['n'], 'old events are marked done, not left pending');
    }

    public function test_the_test_event_goes_to_its_own_webhook_only_whatever_it_subscribed_to(): void
    {
        $a = $this->hook(['message.bounced'], null, 'https://hooks.example.org/a');
        $this->hook(['message.bounced'], null, 'https://hooks.example.org/b');
        $this->assertTrue($this->registry->sendTest($a['id']));
        $this->dispatcher->tick(self::NOW);
        $this->assertSame(['https://hooks.example.org/a'], array_column($this->sent, 'url'));
        $this->assertSame('webhook.test', $this->header($this->sent[0], 'X-Kipsend-Event'));
        $this->assertFalse($this->registry->sendTest(999));
    }

    public function test_redeliver_sends_the_same_event_again_as_a_new_first_attempt(): void
    {
        $h = $this->hook();
        $this->emitDelivered();
        $this->dispatcher->tick(self::NOW);
        $first = json_decode($this->sent[0]['body'], true)['id'];
        $this->assertSame($h['id'], $this->registry->redeliver((int) $this->deliveries()[0]['id']));
        $this->dispatcher->tick(self::NOW + 5);
        $this->assertCount(2, $this->sent);
        $this->assertSame($first, json_decode($this->sent[1]['body'], true)['id'], 'same event id, so the receiver can recognise it');
        $this->assertSame(1, (int) $this->deliveries()[1]['attempt']);
        $this->assertNull($this->registry->redeliver(999));
    }

    /** @param callable():void $duringFirstRequest @return array{0:Dispatcher,1:\ArrayObject<int,string>} */
    private function dispatcherInterrupted(callable $duringFirstRequest, int $status = 500): array
    {
        $urls = new \ArrayObject();
        $d = new Dispatcher($this->db, $this->guard, function (string $url) use ($urls, $duringFirstRequest, $status): array {
            $urls[] = $url;
            if (count($urls) === 1) $duringFirstRequest();
            return ['status' => $status, 'body' => '', 'error' => null];
        });
        return [$d, $urls];
    }

    public function test_switching_a_webhook_off_mid_batch_stops_the_rest_and_queues_no_retry(): void
    {
        $h = $this->hook();
        $this->emitDelivered('msg_000000000000000000000001');
        $this->emitDelivered('msg_000000000000000000000002');
        [$d, $urls] = $this->dispatcherInterrupted(fn () => $this->registry->setActive($h['id'], false));

        $d->tick(self::NOW);

        $this->assertCount(1, $urls, 'nothing is sent after the switch-off');
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->deliveries(), 'state'), 'the in-flight failure stays cancelled and gets no retry');
    }

    public function test_a_request_that_arrived_before_the_switch_off_is_recorded_as_delivered(): void
    {
        $h = $this->hook();
        $this->emitDelivered();
        [$d] = $this->dispatcherInterrupted(fn () => $this->registry->setActive($h['id'], false), 200);

        $d->tick(self::NOW);

        $this->assertSame(['delivered'], array_column($this->deliveries(), 'state'));
    }

    public function test_deleting_a_webhook_mid_request_does_not_crash_the_dispatcher(): void
    {
        $h = $this->hook();
        $this->emitDelivered('msg_000000000000000000000001');
        $this->emitDelivered('msg_000000000000000000000002');
        [$d, $urls] = $this->dispatcherInterrupted(fn () => $this->registry->delete($h['id']));

        $d->tick(self::NOW);

        $this->assertCount(1, $urls);
        $this->assertSame([], $this->deliveries());
    }

    public function test_no_transaction_is_open_while_the_request_is_made(): void
    {
        $depths = [];
        $d = new Dispatcher($this->db, $this->guard, function () use (&$depths): array {
            $depths[] = $this->db->transactionDepth();
            return ['status' => 200, 'body' => '', 'error' => null];
        });
        $this->hook();
        $this->emitDelivered();
        $d->tick(self::NOW);
        $this->assertSame([0], $depths);
    }

    public function test_run_once_drains_the_queue_and_returns(): void
    {
        $this->hook();
        $this->emitDelivered('msg_000000000000000000000001');
        $this->emitDelivered('msg_000000000000000000000002');
        $slept = 0;
        $this->dispatcher->run(true, fn () => false, function () use (&$slept): void { $slept++; });
        $this->assertCount(2, $this->sent);
        $this->assertSame(0, $slept);
    }

    public function test_the_loop_sleeps_one_second_when_idle_and_stops_on_request(): void
    {
        $naps = [];
        $this->dispatcher->run(false, function () use (&$naps): bool { return count($naps) >= 2; }, function (int $s) use (&$naps): void { $naps[] = $s; });
        $this->assertSame([1, 1], $naps);
    }

    public function test_purge_removes_old_history_but_keeps_pending_work(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->dispatcher->tick(self::NOW);
        $old = '2000-01-01 00:00:00';
        $this->db->query('UPDATE webhook_deliveries SET created_at = ?', [$old]);
        $this->db->query('UPDATE webhook_events SET created_at = ?', [$old]);
        $this->emitDelivered('msg_000000000000000000000009');
        $this->assertGreaterThan(0, $this->dispatcher->purge(30));
        $this->assertSame(0, $this->rowCount('webhook_deliveries'));
        $this->assertSame(1, $this->rowCount('webhook_events'), 'the recent event stays');
    }

    public function test_fan_out_marks_a_whole_batch_of_events_in_one_update(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->emitDelivered();
        $this->emitDelivered();
        $updates = [];
        $this->db->onQuery(function (string $q) use (&$updates): void {
            if (str_contains($q, 'UPDATE webhook_events')) $updates[] = $q;
        });
        $this->assertSame(3, $this->dispatcher->fanOut(self::NOW));
        $this->db->onQuery(static fn () => null);

        $this->assertCount(1, $updates);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM webhook_events WHERE fanned_out_at IS NULL')['n']);
        $this->assertSame(3, (int) $this->db->one('SELECT COUNT(*) AS n FROM webhook_deliveries')['n']);
        $this->assertSame(0, $this->dispatcher->fanOut(self::NOW), 'nothing is fanned out twice');
    }
}
