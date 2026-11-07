<?php // tests/Ops/BlocklistsTest.php
namespace App\Tests\Ops;
use App\Ops\Blocklists;
use App\Tests\Dns\FakeZone;

final class BlocklistsTest extends OpsTestCase
{
    private FakeZone $zone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zone = new FakeZone();
    }

    private function lists(string $dqs = '', array $urls = []): Blocklists
    {
        return new Blocklists($this->db, $this->zone->resolver(), $this->alerts, '192.0.2.10', Blocklists::DEFAULT_ZONES, $dqs, $urls, fn() => $this->now);
    }

    public function test_a_clear_address_is_clear_everywhere_and_silent(): void
    {
        $r = $this->lists()->check();
        $this->assertSame(['clear'], array_values(array_unique(array_column($r, 'status'))));
        $this->assertSame([], $this->emails());
        $this->assertSame(4, (int) $this->db->one('SELECT COUNT(*) n FROM blocklist_checks WHERE listed = 0')['n']);
    }

    public function test_a_127_answer_is_a_listing_with_a_reason_and_a_next_steps_alert(): void
    {
        $this->zone->zone['10.2.0.192.dnsbl.dronebl.org'] = ['A' => ['127.0.0.9']];
        $r = $this->lists(urls: ['dnsbl.dronebl.org' => 'https://remove.example.net/drone'])->check();
        $this->assertSame('listed', $r['dnsbl.dronebl.org']['status']);
        $this->assertSame('127.0.0.9', $r['dnsbl.dronebl.org']['code']);
        $this->assertNotSame('', $r['dnsbl.dronebl.org']['reason']);
        $mail = $this->emails()[0];
        $this->assertStringContainsString('dnsbl.dronebl.org', $mail);
        $this->assertStringContainsString('https://remove.example.net/drone', $mail);
        $this->assertStringContainsString('192.0.2.10', $mail);
        $this->assertStringContainsString('docs/blocklist-runbook.md', $mail);
        $this->assertStringContainsString('blocklist:status', $mail);
        $row = $this->db->one("SELECT * FROM blocklist_checks WHERE zone = 'dnsbl.dronebl.org'");
        $this->assertSame(1, (int) $row['listed']);
        $this->assertNotNull($row['first_seen_listed']);
    }

    public function test_the_same_listing_does_not_alert_twice_and_keeps_the_first_seen_time(): void
    {
        $this->zone->zone['10.2.0.192.bl.spamcop.net'] = ['A' => ['127.0.0.2']];
        $l = $this->lists();
        $l->check();
        $first = $this->db->one("SELECT first_seen_listed f FROM blocklist_checks WHERE zone = 'bl.spamcop.net'")['f'];
        $this->now += 3600;
        $l->check();
        $this->assertCount(1, $this->emails());
        $this->assertSame($first, $this->db->one("SELECT first_seen_listed f FROM blocklist_checks WHERE zone = 'bl.spamcop.net'")['f']);
    }

    public function test_delisting_sends_a_recovered_note(): void
    {
        $this->zone->zone['10.2.0.192.bl.spamcop.net'] = ['A' => ['127.0.0.2']];
        $l = $this->lists();
        $l->check();
        unset($this->zone->zone['10.2.0.192.bl.spamcop.net']);
        $this->now += 3600;
        $this->assertSame('clear', $l->check()['bl.spamcop.net']['status']);
        $this->assertStringContainsString('Recovered', $this->emails()[1]);
    }

    public function test_a_timeout_is_unknown_never_listed_and_keeps_the_old_state(): void
    {
        $this->zone->zone['10.2.0.192.psbl.surriel.com'] = ['A' => 'timeout'];
        $r = $this->lists()->check();
        $this->assertSame('unknown', $r['psbl.surriel.com']['status']);
        $this->assertSame([], $this->emails());
        $this->assertSame(0, (int) $this->db->one("SELECT listed FROM blocklist_checks WHERE zone = 'psbl.surriel.com'")['listed']);
    }

    public function test_a_timeout_after_a_listing_does_not_clear_it(): void
    {
        $this->zone->zone['10.2.0.192.psbl.surriel.com'] = ['A' => ['127.0.0.2']];
        $l = $this->lists();
        $l->check();
        $this->zone->zone['10.2.0.192.psbl.surriel.com'] = ['A' => 'timeout'];
        $this->now += 3600;
        $this->assertSame('unknown', $l->check()['psbl.surriel.com']['status']);
        $this->assertSame(1, (int) $this->db->one("SELECT listed FROM blocklist_checks WHERE zone = 'psbl.surriel.com'")['listed']);
        $this->assertCount(1, $this->emails(), 'no false recovery');
    }

    public function test_a_refused_spamhaus_query_is_unknown(): void
    {
        $this->zone->zone['10.2.0.192.mykey.zen.dq.spamhaus.net'] = ['A' => ['127.255.255.254']];
        $r = $this->lists('mykey')->check();
        $this->assertSame('unknown', $r['zen.dq.spamhaus.net']['status']);
    }

    public function test_spamhaus_is_queried_with_the_key_only_when_set_and_the_key_is_never_shown(): void
    {
        $this->assertArrayNotHasKey('zen.dq.spamhaus.net', $this->lists()->check());
        $this->zone->zone['10.2.0.192.mykey.zen.dq.spamhaus.net'] = ['A' => ['127.0.0.2']];
        $r = $this->lists('mykey')->check();
        $this->assertSame('listed', $r['zen.dq.spamhaus.net']['status']);
        $this->assertStringNotContainsString('mykey', $this->emails()[0]);
        $this->assertStringNotContainsString('mykey', $this->posts[0]['body']);
        $this->assertStringNotContainsString('mykey', json_encode($this->db->all('SELECT * FROM blocklist_checks')));
    }

    public function test_only_listed_rechecks_just_the_lists_that_list_us(): void
    {
        $this->zone->zone['10.2.0.192.bl.spamcop.net'] = ['A' => ['127.0.0.2']];
        $l = $this->lists();
        $l->check();
        $this->assertSame(['bl.spamcop.net'], array_keys($l->check(true)));
    }

    public function test_the_address_is_reversed(): void
    {
        $this->assertSame('10.2.0.192', Blocklists::reverseIp('192.0.2.10'));
    }
}
