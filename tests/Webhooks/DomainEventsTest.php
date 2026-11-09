<?php // tests/Webhooks/DomainEventsTest.php
namespace App\Tests\Webhooks;
use App\Dns\Records;
use App\Mail\Sendmail;
use App\Ops\{CircuitBreaker, Services};
use App\Tests\Dns\FakeZone;
use App\Tests\Ops\OpsTestCase;

/** domain.paused (the breaker) and domain.dns_failed (a scheduled DNS check turning bad). */
final class DomainEventsTest extends OpsTestCase
{
    private FakeZone $zone;

    private function events(string $event): int
    {
        return (int) $this->db->one('SELECT COUNT(*) c FROM webhook_events WHERE event = ?', [$event])['c'];
    }

    private function runBreaker(): void
    {
        (new CircuitBreaker($this->db, $this->alerts, [], fn() => $this->now))->evaluate();
    }

    private function services(): Services
    {
        $this->zone ??= new FakeZone();
        return new Services($this->db, ['kipsend' => [
            'server_ip' => '192.0.2.10', 'helo_name' => 'mail.example.com', 'alert_email' => 'owner@example.net',
            'alert_from' => 'alerts@mail.example.com', 'alert_webhook_url' => '', 'postfix_dir' => $this->spool . '/pf',
            'dkim_dir' => $this->spool . '/dkim', 'retention_days' => 30, 'warmup_start' => 50, 'breaker' => [],
            'blocklist_zones' => \App\Ops\Blocklists::DEFAULT_ZONES, 'blocklist_removal_urls' => [],
        ]], [
            'resolver' => $this->zone->resolver(), 'clock' => fn() => $this->now, 'http' => fn() => 200,
            'sendmail' => new Sendmail(dirname(__DIR__, 2) . '/bin/fake-sendmail'),
        ]);
    }

    private function checks(Services $s): void { $s->tasks()['sixhourly']['domain_checks'](); }

    private function publishAll(): void
    {
        $d = $this->db->one("SELECT * FROM domains WHERE name = 'example.com'");
        $s = $this->services();
        $s->dkim()->generate((int) $d['id'], 'example.com', 'ks1');
        $s->dkim()->activate((int) $d['id'], 'ks1');
        foreach (Records::for($d, $s->dkim()->forDomain((int) $d['id']), '192.0.2.10', 'mail.example.com') as $r) {
            if ($r['type'] === 'PTR') continue;
            $v = $r['check'] === 'dmarc' ? preg_replace('/\bp=none\b/', 'p=quarantine', $r['value']) : $r['value'];
            $this->zone->zone[rtrim(strtolower($r['host']), '.')][$r['type']][] = $v;
        }
    }

    public function test_the_breaker_emits_domain_paused_when_it_pauses_a_domain(): void
    {
        $this->traffic(100, 6);
        $this->runBreaker();
        $evt = $this->db->one("SELECT * FROM webhook_events WHERE event = 'domain.paused'");
        $this->assertNotNull($evt);
        $payload = json_decode($evt['payload'], true);
        $this->assertSame('example.com', $payload['data']['domain']);
        $this->assertStringContainsString('Bounce rate 6 percent', $payload['data']['reason']);
        $this->assertSame(1, (int) $evt['domain_id']);
    }

    public function test_a_domain_already_paused_emits_nothing_new(): void
    {
        $this->traffic(100, 6);
        $this->runBreaker();
        $this->runBreaker();
        $this->assertSame(1, $this->events('domain.paused'));
    }

    public function test_a_key_pause_emits_no_domain_event(): void
    {
        $this->db->query("INSERT INTO api_keys (name, key_hash, key_prefix, created_at) VALUES ('k','h','p','2026-01-01 00:00:00')");
        $keyId = (int) $this->db->lastInsertId();
        // 100 sends and 6 bounces for the key, spread over three domains so no single domain has the 50 sends to be judged.
        foreach ([2, 3] as $n) $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES (?,?,'active','2026-01-01 00:00:00')", ["d$n.test", "b.d$n.test"]);
        $this->traffic(34, 2, 0, $keyId, 1);
        $this->traffic(33, 2, 0, $keyId, 2);
        $this->traffic(33, 2, 0, $keyId, 3);
        $this->runBreaker();
        $this->assertNotNull($this->db->one('SELECT paused_at FROM api_keys WHERE id = ?', [$keyId])['paused_at']);
        $this->assertSame(0, $this->events('domain.paused'));
    }

    public function test_dns_turning_bad_emits_domain_dns_failed_once(): void
    {
        $s = $this->services(); // nothing published
        $this->checks($s);
        $this->assertSame(1, $this->events('domain.dns_failed'));
        $p = json_decode($this->db->one("SELECT payload FROM webhook_events WHERE event = 'domain.dns_failed'")['payload'], true);
        $this->assertSame('example.com', $p['data']['domain']);
        $this->assertNotEmpty($p['data']['checks']);
        $this->assertArrayHasKey('name', $p['data']['checks'][0]);
        $this->assertArrayHasKey('message', $p['data']['checks'][0]);
        $this->now += 3600;
        $this->checks($s);
        $this->assertSame(1, $this->events('domain.dns_failed'), 'state unchanged: nothing new');
    }

    public function test_the_event_survives_a_failure_while_recording_the_alert_state(): void
    {
        $this->db->query("CREATE TRIGGER no_alerts BEFORE INSERT ON alerts BEGIN SELECT RAISE(ABORT, 'boom'); END");
        try { $this->checks($this->services()); $this->fail('recording the alert should have failed'); }
        catch (\Throwable $e) { $this->assertStringContainsString('boom', $e->getMessage()); }
        $this->assertSame(1, $this->events('domain.dns_failed'), 'emitted before the state write, so it is not lost');
    }

    public function test_dns_that_stays_good_emits_nothing(): void
    {
        $this->publishAll();
        $s = $this->services();
        $this->checks($s);
        $this->now += 3600;
        $this->checks($s);
        $this->assertSame('ok', $this->db->one('SELECT state FROM alerts WHERE "key" = ?', ['dns:example.com'])['state']);
        $this->assertSame(0, $this->events('domain.dns_failed'));
    }

    public function test_the_new_events_can_be_subscribed_to(): void
    {
        $this->assertContains('domain.paused', \App\Webhooks\Emitter::EVENTS);
        $this->assertContains('domain.dns_failed', \App\Webhooks\Emitter::EVENTS);
    }
}
