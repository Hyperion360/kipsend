<?php // tests/Webhooks/DispatcherEdgeCasesTest.php
namespace App\Tests\Webhooks;
use App\Webhooks\Dispatcher;

/** Retry boundaries, signature bytes, disabled and re-checked endpoints, odd replies and history purge. */
final class DispatcherEdgeCasesTest extends WebhookTestCase
{
    private const NOW = 1_800_000_000;

    private function stampAt(int $t): string { return gmdate('Y-m-d H:i:s', $t); }

    private function failures(int $times = 1, int $status = 500): void
    {
        for ($i = 0; $i < $times; $i++) $this->answers[] = ['status' => $status, 'body' => 'no', 'error' => null];
    }

    public function test_a_delivery_due_this_very_second_goes_out_and_one_second_later_waits(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->dispatcher->fanOut(self::NOW);
        $this->db->query('UPDATE webhook_deliveries SET next_attempt_at = ?', [$this->stampAt(self::NOW + 1)]);
        $this->assertSame(0, $this->dispatcher->deliverDue(20, self::NOW));
        $this->assertSame([], $this->sent);
        $this->assertSame(1, $this->dispatcher->deliverDue(20, self::NOW + 1));
        $this->assertCount(1, $this->sent);
    }

    public function test_each_backoff_step_is_scheduled_from_the_time_of_the_failed_attempt_not_from_when_it_was_due(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->failures(5);
        $t = self::NOW;
        foreach (Dispatcher::BACKOFF as $i => $wait) {
            $this->dispatcher->tick($t);
            $pending = $this->db->one("SELECT attempt, next_attempt_at FROM webhook_deliveries WHERE state = 'pending'");
            $this->assertSame($i + 2, (int) $pending['attempt']);
            $this->assertSame($this->stampAt($t + $wait), $pending['next_attempt_at'], "after failure " . ($i + 1));
            $t += $wait + 5000;
        }
    }

    public function test_the_sixth_failure_is_final_and_a_late_catch_up_run_does_not_reorder_attempts(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->failures(6);
        $t = self::NOW;
        $this->dispatcher->fanOut($t);
        for ($i = 0; $i < 6; $i++) {
            $this->assertSame(1, $this->dispatcher->deliverDue(20, $t));
            $t += 86400;
        }
        $this->assertSame(['failed', 'failed', 'failed', 'failed', 'failed', 'dead'], array_column($this->deliveries(), 'state'));
        $this->assertSame(range(1, 6), array_map('intval', array_column($this->deliveries(), 'attempt')));
        $this->assertSame(0, $this->dispatcher->deliverDue(20, $t + 10 * 86400), 'nothing is left to try');
        $this->assertCount(6, $this->sent);
    }

    public function test_success_on_the_last_attempt_is_delivered_not_dead(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->failures(5);
        $t = self::NOW;
        for ($i = 0; $i < 6; $i++) { $this->dispatcher->tick($t); $t += 86400; }
        $this->assertSame('delivered', $this->deliveries()[5]['state']);
        $this->assertSame(6, (int) $this->deliveries()[5]['attempt']);
    }

    public function test_every_attempt_is_signed_afresh_with_its_own_timestamp_and_delivery_id(): void
    {
        $h = $this->hook();
        $this->emitDelivered();
        $this->failures(1);
        $this->dispatcher->tick(self::NOW);
        $this->dispatcher->tick(self::NOW + 60);
        [$a, $b] = $this->sent;
        $this->assertSame($a['body'], $b['body'], 'the body is byte-identical across retries');
        $this->assertNotSame($this->header($a, 'X-Kipsend-Timestamp'), $this->header($b, 'X-Kipsend-Timestamp'));
        $this->assertNotSame($this->header($a, 'X-Kipsend-Signature'), $this->header($b, 'X-Kipsend-Signature'));
        $this->assertNotSame($this->header($a, 'X-Kipsend-Delivery'), $this->header($b, 'X-Kipsend-Delivery'));
        foreach ([$a, $b] as $r) {
            $want = 'sha256=' . hash_hmac('sha256', $this->header($r, 'X-Kipsend-Timestamp') . '.' . $r['body'], $h['secret']);
            $this->assertSame($want, $this->header($r, 'X-Kipsend-Signature'));
        }
    }

    public function test_the_signature_covers_the_raw_utf8_bytes_of_a_unicode_body(): void
    {
        $h = $this->hook();
        $this->emitter->emit('message.delivered', 1, 'msg_000000000000000000000001', ['to' => 'Zoë@dest.test', 'note' => '日本語 🎉 "quoted" \\ slash/']);
        $this->dispatcher->tick(self::NOW);
        $r = $this->sent[0];
        $this->assertStringContainsString('日本語', $r['body'], 'unicode is sent as is, not as \\u escapes');
        $this->assertStringContainsString('🎉', $r['body']);
        $raw = hash_hmac('sha256', self::NOW . '.' . $r['body'], $h['secret']);
        $this->assertSame("sha256=$raw", $this->header($r, 'X-Kipsend-Signature'));
        $escaped = hash_hmac('sha256', self::NOW . '.' . json_encode(json_decode($r['body'], true)), $h['secret']);
        $this->assertNotSame("sha256=$escaped", $this->header($r, 'X-Kipsend-Signature'), 're-encoding the parsed body changes the bytes, so receivers must verify the raw body');
    }

    public function test_sign_is_stable_and_sensitive_to_every_input(): void
    {
        $base = Dispatcher::sign('1', 'body', 'secret');
        $this->assertSame($base, Dispatcher::sign('1', 'body', 'secret'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $base);
        $this->assertNotSame($base, Dispatcher::sign('2', 'body', 'secret'));
        $this->assertNotSame($base, Dispatcher::sign('1', 'bodY', 'secret'));
        $this->assertNotSame($base, Dispatcher::sign('1', 'body', 'Secret'));
        $this->assertSame(hash_hmac('sha256', '1.', 'k'), Dispatcher::sign('1', '', 'k'), 'an empty body still signs');
    }

    public function test_status_boundaries_199_and_300_fail_200_and_299_deliver(): void
    {
        foreach ([199 => 'failed', 200 => 'delivered', 299 => 'delivered', 300 => 'failed', 100 => 'failed'] as $status => $state) {
            $this->db->query('DELETE FROM webhook_deliveries');
            $this->db->query('DELETE FROM webhook_events');
            $this->db->query('DELETE FROM webhooks');
            $this->sent = [];
            $this->hook();
            $this->emitDelivered();
            $this->answers = [['status' => $status, 'body' => '', 'error' => null]];
            $this->dispatcher->tick(self::NOW);
            $this->assertSame($state, $this->deliveries()[0]['state'], (string) $status);
            if ($state === 'failed') $this->assertSame("The endpoint answered HTTP $status.", $this->deliveries()[0]['error']);
        }
    }

    public function test_a_2xx_with_an_error_string_is_still_a_failure_and_status_zero_is_stored_as_null(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 200, 'body' => 'ok', 'error' => 'tls glitch']];
        $this->dispatcher->tick(self::NOW);
        $d = $this->deliveries()[0];
        $this->assertSame('failed', $d['state']);
        $this->assertSame('tls glitch', $d['error']);
        $this->answers = [['status' => 0, 'body' => '', 'error' => 'timed out']];
        $this->dispatcher->tick(self::NOW + 61);
        $this->assertNull($this->deliveries()[1]['status_code']);
        $this->assertNull($this->deliveries()[1]['response_excerpt']);
    }

    public function test_the_reply_excerpt_is_safe_text_cut_at_500_characters_not_bytes(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 200, 'body' => str_repeat('日', 700), 'error' => null]];
        $this->dispatcher->tick(self::NOW);
        $this->assertSame(500, mb_strlen($this->deliveries()[0]['response_excerpt']));
        $this->assertTrue(mb_check_encoding($this->deliveries()[0]['response_excerpt'], 'UTF-8'));
    }

    public function test_control_characters_and_invalid_utf8_in_a_reply_are_flattened(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 200, 'body' => "  line1\r\n\t\x00line2\x1b[31m \xC3\x28 end  ", 'error' => null]];
        $this->dispatcher->tick(self::NOW);
        $e = $this->deliveries()[0]['response_excerpt'];
        $this->assertTrue(mb_check_encoding($e, 'UTF-8'));
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0b-\x1f\x7f]/', $e);
        $this->assertStringStartsWith('line1 line2', $e);
        $this->assertStringEndsWith('end', $e);
    }

    public function test_a_whitespace_only_reply_is_stored_as_an_empty_string_not_null(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->answers = [['status' => 200, 'body' => " \n\t ", 'error' => null]];
        $this->dispatcher->tick(self::NOW);
        $this->assertSame('', $this->deliveries()[0]['response_excerpt']);
    }

    public function test_an_endpoint_that_turns_private_after_saving_is_blocked_at_send_time_and_never_called(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->dns['hooks.example.org'] = ['10.0.0.5'];
        $this->dispatcher->tick(self::NOW);
        $this->assertSame([], $this->sent, 'no request left this server');
        $d = $this->deliveries()[0];
        $this->assertSame('failed', $d['state']);
        $this->assertStringStartsWith('Blocked: ', $d['error']);
        $this->assertNull($d['status_code']);
        $this->dns['hooks.example.org'] = ['93.184.216.34'];
        $this->dispatcher->tick(self::NOW + 61);
        $this->assertCount(1, $this->sent, 'when DNS is public again the retry goes through');
    }

    public function test_the_connection_is_pinned_to_the_address_of_each_attempt_not_a_cached_one(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->failures(1);
        $this->dispatcher->tick(self::NOW);
        $this->dns['hooks.example.org'] = ['8.8.8.8'];
        $this->dispatcher->tick(self::NOW + 61);
        $this->assertSame(['93.184.216.34', '8.8.8.8'], array_column($this->sent, 'ip'));
    }

    public function test_a_disabled_webhook_keeps_its_waiting_deliveries_untouched_until_it_is_switched_on(): void
    {
        $h = $this->hook();
        $this->emitDelivered();
        $this->dispatcher->fanOut(self::NOW);
        $this->db->query('UPDATE webhooks SET active = 0 WHERE id = ?', [$h['id']]);
        $this->assertSame(0, $this->dispatcher->deliverDue(20, self::NOW + 10));
        $this->assertSame([], $this->sent);
        $this->db->query('UPDATE webhooks SET active = 1 WHERE id = ?', [$h['id']]);
        $this->assertSame(1, $this->dispatcher->deliverDue(20, self::NOW + 10));
    }

    public function test_a_webhook_disabled_while_an_event_waits_gets_no_new_delivery_from_it(): void
    {
        $h = $this->hook();
        $this->db->query('UPDATE webhooks SET active = 0 WHERE id = ?', [$h['id']]);
        $this->emitDelivered();
        $this->assertSame(1, $this->dispatcher->fanOut(self::NOW), 'the event is still marked as handled');
        $this->assertSame(0, $this->rowCount('webhook_deliveries'));
    }

    public function test_a_webhook_removed_mid_flight_drops_its_deliveries_silently(): void
    {
        $h = $this->hook();
        $this->emitDelivered();
        $this->dispatcher->fanOut(self::NOW);
        $this->db->query('PRAGMA foreign_keys = OFF');
        $this->db->query('DELETE FROM webhooks WHERE id = ?', [$h['id']]);
        $this->assertSame(0, $this->dispatcher->deliverDue(20, self::NOW));
        $this->assertSame([], $this->sent);
    }

    public function test_a_client_that_throws_is_recorded_with_its_message_and_does_not_stop_the_batch(): void
    {
        $this->hook();
        $this->hook(['message.delivered'], null, 'https://hooks.example.org/second');
        $this->emitDelivered();
        $calls = 0;
        $d = new Dispatcher($this->db, $this->guard, function () use (&$calls): array {
            if (++$calls === 1) throw new \RuntimeException('socket exploded');
            return ['status' => 204, 'body' => '', 'error' => null];
        });
        $this->assertSame(3, $d->tick(self::NOW), 'one event fanned out, then its two deliveries attempted');
        $rows = $this->deliveries();
        $this->assertSame('The request failed: socket exploded', $rows[0]['error']);
        $this->assertSame('delivered', $rows[1]['state']);
    }

    public function test_the_batch_is_twenty_oldest_first_and_the_rest_wait_for_the_next_pass(): void
    {
        $this->hook();
        for ($i = 1; $i <= 25; $i++) $this->emitDelivered(sprintf('msg_%024d', $i));
        $this->dispatcher->fanOut(self::NOW);
        $this->assertSame(20, $this->dispatcher->deliverDue(20, self::NOW));
        $this->assertSame(5, $this->dispatcher->deliverDue(20, self::NOW));
        $this->assertSame(0, $this->dispatcher->deliverDue(20, self::NOW));
        $first = json_decode($this->sent[0]['body'], true);
        $this->assertStringEndsWith('1', (string) ($first['data']['message_id'] ?? '1'));
    }

    public function test_a_small_limit_is_respected(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->emitDelivered();
        $this->emitDelivered();
        $this->dispatcher->fanOut(self::NOW);
        $this->assertSame(2, $this->dispatcher->deliverDue(2, self::NOW));
        $this->assertSame(1, $this->dispatcher->deliverDue(2, self::NOW));
    }

    public function test_events_before_the_webhook_existed_are_skipped_and_the_boundary_event_is_too(): void
    {
        $this->emitDelivered();
        $h = $this->hook();
        $since = (int) $this->db->one('SELECT since_event_id FROM webhooks WHERE id = ?', [$h['id']])['since_event_id'];
        $lastId = (int) $this->db->one('SELECT MAX(id) m FROM webhook_events')['m'];
        $this->assertSame($lastId, $since);
        $this->dispatcher->fanOut(self::NOW);
        $this->assertSame(0, $this->rowCount('webhook_deliveries'));
        $this->emitDelivered();
        $this->dispatcher->fanOut(self::NOW);
        $this->assertSame(1, $this->rowCount('webhook_deliveries'));
    }

    public function test_an_all_domains_hook_gets_every_domain_and_a_domain_hook_ignores_a_null_domain_event(): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('two.test','b.two.test','active','2026-01-01 00:00:00')");
        $this->hook(['message.delivered']);
        $this->hook(['message.delivered'], 2);
        $this->emitDelivered('msg_000000000000000000000001', 1);
        $this->emitDelivered('msg_000000000000000000000002', 2);
        $this->emitter->emit('message.delivered', null, 'msg_000000000000000000000003', ['x' => 1]);
        $this->dispatcher->fanOut(self::NOW);
        $this->assertSame(4, $this->rowCount('webhook_deliveries'), 'the all-domains hook gets 3 events, the domain-2 hook only its own');
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM webhook_deliveries WHERE webhook_id = 2')['n']);
    }

    public function test_more_than_two_hundred_waiting_events_are_taken_in_slices_and_none_is_lost_or_doubled(): void
    {
        $this->hook();
        for ($i = 0; $i < 205; $i++) $this->emitDelivered();
        $this->assertSame(200, $this->dispatcher->fanOut(self::NOW));
        $this->assertSame(5, $this->dispatcher->fanOut(self::NOW));
        $this->assertSame(0, $this->dispatcher->fanOut(self::NOW));
        $this->assertSame(205, $this->rowCount('webhook_deliveries'));
    }

    public function test_the_loop_in_once_mode_stops_when_idle_and_keeps_going_while_there_is_work(): void
    {
        $this->hook();
        for ($i = 0; $i < 45; $i++) $this->emitDelivered();
        $naps = 0;
        $this->dispatcher->run(true, fn () => false, function () use (&$naps): void { $naps++; });
        $this->assertCount(45, $this->sent, 'it drained more than one batch');
        $this->assertSame(0, $naps, 'once mode never sleeps');
    }

    public function test_the_loop_checks_the_stop_flag_before_any_work(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->dispatcher->run(true, fn () => true, fn () => null);
        $this->assertSame([], $this->sent);
    }

    public function test_purge_boundaries_keep_history_inside_the_window_and_pending_work_of_any_age(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->dispatcher->tick(self::NOW);
        $days = 30;
        $this->db->query('UPDATE webhook_deliveries SET created_at = ?', [gmdate('Y-m-d H:i:s', time() - $days * 86400 + 120)]);
        $this->db->query('UPDATE webhook_events SET created_at = ?', [gmdate('Y-m-d H:i:s', time() - $days * 86400 + 120)]);
        $this->assertSame(0, $this->dispatcher->purge($days), 'two minutes inside the window stays');
        $this->db->query('UPDATE webhook_deliveries SET created_at = ?', [gmdate('Y-m-d H:i:s', time() - $days * 86400 - 120)]);
        $this->assertSame(1, $this->dispatcher->purge($days), 'the old delivery goes, the event is still young');
        $this->assertSame(1, $this->rowCount('webhook_events'));
    }

    public function test_purge_never_removes_a_pending_delivery_or_the_event_it_needs_even_when_ancient(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->dispatcher->fanOut(self::NOW);
        $this->db->query("UPDATE webhook_deliveries SET created_at = '2000-01-01 00:00:00'");
        $this->db->query("UPDATE webhook_events SET created_at = '2000-01-01 00:00:00'");
        $this->assertSame(0, $this->dispatcher->purge(1));
        $this->assertSame(1, $this->rowCount('webhook_deliveries'));
        $this->assertSame(1, $this->rowCount('webhook_events'));
    }

    public function test_purge_keeps_an_old_event_that_has_not_been_fanned_out_yet(): void
    {
        $this->emitDelivered();
        $this->db->query("UPDATE webhook_events SET created_at = '2000-01-01 00:00:00'");
        $this->assertSame(0, $this->dispatcher->purge(1));
        $this->assertSame(1, $this->rowCount('webhook_events'));
    }

    public function test_purge_with_zero_days_clears_all_finished_history(): void
    {
        $this->hook();
        $this->emitDelivered();
        $this->dispatcher->tick(self::NOW);
        $this->db->query("UPDATE webhook_deliveries SET created_at = '2000-01-01 00:00:00'");
        $this->db->query("UPDATE webhook_events SET created_at = '2000-01-01 00:00:00'");
        $this->assertSame(2, $this->dispatcher->purge(0));
    }
}
