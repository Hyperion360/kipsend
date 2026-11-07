<?php // tests/Ops/BlocklistsEdgeCasesTest.php
namespace App\Tests\Ops;

use App\Ops\Blocklists;
use App\Tests\Dns\FakeZone;
use PHPUnit\Framework\Attributes\DataProvider;

/** How a list's answer is read, what is remembered between runs, and the wording of reasons and removal links. */
final class BlocklistsEdgeCasesTest extends OpsTestCase
{
    private FakeZone $zone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zone = new FakeZone();
    }

    private function lists(string $ip = '192.0.2.10', array $zones = ['bl.spamcop.net'], string $dqs = '', array $urls = []): Blocklists
    {
        return new Blocklists($this->db, $this->zone->resolver(), $this->alerts, $ip, $zones, $dqs, $urls, fn() => $this->now);
    }

    private function answer(string $name, array|string $a): void { $this->zone->zone[$name] = ['A' => $a]; }

    private function row(string $zone): ?array { return $this->db->one('SELECT * FROM blocklist_checks WHERE zone = ?', [$zone]); }

    // ---- reading answers ----

    /** @return array<string, array{array|string, string}> */
    public static function answers(): array
    {
        return [
            'a plain 127 answer lists' => [['127.0.0.2'], 'listed'],
            'any 127 address lists' => [['127.1.2.3'], 'listed'],
            'the last 127 before the refusal range lists' => [['127.255.254.1'], 'listed'],
            'a refusal code is unknown' => [['127.255.255.254'], 'unknown'],
            'a refusal code of any last byte is unknown' => [['127.255.255.1'], 'unknown'],
            'a public address is unknown' => [['198.51.100.7'], 'unknown'],
            'a private address is unknown' => [['10.0.0.1'], 'unknown'],
            'something that only looks like 127 is unknown' => [['1270.0.0.1'], 'unknown'],
            'a timeout is unknown' => ['timeout', 'unknown'],
            'a resolver error is unknown' => ['error', 'unknown'],
            'no such name is clear' => ['nxdomain', 'clear'],
            'no data is clear' => ['nodata', 'clear'],
        ];
    }

    #[DataProvider('answers')]
    public function test_the_answer_decides_listed_clear_or_unknown(array|string $answer, string $status): void
    {
        $this->answer('10.2.0.192.bl.spamcop.net', $answer);
        $r = $this->lists()->check();
        $this->assertSame($status, $r['bl.spamcop.net']['status']);
    }

    public function test_only_the_first_record_is_read(): void
    {
        $this->answer('10.2.0.192.bl.spamcop.net', ['198.51.100.7', '127.0.0.2']);
        $this->assertSame('unknown', $this->lists()->check()['bl.spamcop.net']['status']);
        $this->answer('10.2.0.192.bl.spamcop.net', ['127.0.0.2', '198.51.100.7']);
        $this->assertSame('listed', $this->lists()->check()['bl.spamcop.net']['status']);
    }

    public function test_the_refusal_reason_tells_the_operator_what_to_check_and_does_not_blame_the_address(): void
    {
        $this->answer('10.2.0.192.bl.spamcop.net', ['127.255.255.254']);
        $r = $this->lists()->check()['bl.spamcop.net'];
        $this->assertNull($r['code']);
        $this->assertStringContainsString('refused the query', $r['reason']);
        $this->assertSame(0, (int) $this->row('bl.spamcop.net')['listed']);
        $this->assertStringContainsString('refused the query', $this->row('bl.spamcop.net')['error']);
        $this->assertSame([], $this->emails());
    }

    public function test_a_public_address_answer_is_reported_with_the_lookup_status_as_the_reason(): void
    {
        $this->answer('10.2.0.192.bl.spamcop.net', ['198.51.100.7']);
        $this->assertSame('ok', $this->lists()->check()['bl.spamcop.net']['reason']);
        $this->answer('10.2.0.192.bl.spamcop.net', 'timeout');
        $this->assertSame('timeout', $this->lists()->check()['bl.spamcop.net']['reason']);
    }

    // ---- remembered state ----

    public function test_a_first_unknown_creates_a_clear_row_with_the_error_and_a_later_unknown_only_touches_it(): void
    {
        $this->answer('10.2.0.192.bl.spamcop.net', 'timeout');
        $this->lists()->check();
        $row = $this->row('bl.spamcop.net');
        $this->assertSame([0, 'timeout', $this->stamp()], [(int) $row['listed'], $row['error'], $row['checked_at']]);

        $this->answer('10.2.0.192.bl.spamcop.net', ['127.0.0.2']);
        $this->lists()->check();
        $this->now += 600;
        $this->answer('10.2.0.192.bl.spamcop.net', 'error');
        $this->lists()->check();
        $after = $this->row('bl.spamcop.net');
        $this->assertSame(1, (int) $after['listed'], 'a failed lookup does not clear a listing');
        $this->assertSame('127.0.0.2', $after['return_code']);
        $this->assertSame('error', $after['error']);
        $this->assertSame($this->stamp(), $after['checked_at']);
    }

    public function test_a_clean_answer_wipes_the_old_code_reason_error_and_first_seen_time(): void
    {
        $this->answer('10.2.0.192.bl.spamcop.net', ['127.0.0.2']);
        $this->lists()->check();
        unset($this->zone->zone['10.2.0.192.bl.spamcop.net']);
        $this->now += 60;
        $this->lists()->check();
        $row = $this->row('bl.spamcop.net');
        $this->assertSame([0, null, null, null, null], [(int) $row['listed'], $row['return_code'], $row['reason'], $row['error'], $row['first_seen_listed']]);
    }

    public function test_listed_again_after_a_clear_starts_a_new_first_seen_time(): void
    {
        $name = '10.2.0.192.bl.spamcop.net';
        $this->answer($name, ['127.0.0.2']);
        $this->lists()->check();
        $firstTime = $this->row('bl.spamcop.net')['first_seen_listed'];
        unset($this->zone->zone[$name]);
        $this->now += 3600;
        $this->lists()->check();
        $this->answer($name, ['127.0.0.2']);
        $this->now += 3600;
        $this->lists()->check();
        $this->assertSame($this->stamp(), $this->row('bl.spamcop.net')['first_seen_listed']);
        $this->assertNotSame($firstTime, $this->row('bl.spamcop.net')['first_seen_listed']);
    }

    public function test_a_listing_whose_first_seen_time_was_lost_gets_one_now(): void
    {
        $name = '10.2.0.192.bl.spamcop.net';
        $this->answer($name, ['127.0.0.2']);
        $this->lists()->check();
        $this->db->query("UPDATE blocklist_checks SET first_seen_listed = NULL WHERE zone = 'bl.spamcop.net'");
        $this->now += 60;
        $this->lists()->check();
        $this->assertSame($this->stamp(), $this->row('bl.spamcop.net')['first_seen_listed']);
    }

    public function test_the_code_changing_while_listed_updates_the_reason_but_keeps_the_start_time(): void
    {
        $name = '10.2.0.192.dnsbl.dronebl.org';
        $this->answer($name, ['127.0.0.3']);
        $l = $this->lists('192.0.2.10', ['dnsbl.dronebl.org']);
        $l->check();
        $start = $this->row('dnsbl.dronebl.org')['first_seen_listed'];
        $this->answer($name, ['127.0.0.8']);
        $this->now += 3600;
        $l->check();
        $row = $this->row('dnsbl.dronebl.org');
        $this->assertSame('DroneBL: open SOCKS proxy', $row['reason']);
        $this->assertSame($start, $row['first_seen_listed']);
    }

    // ---- check(): inputs ----

    public function test_without_a_server_address_there_is_nothing_to_look_up(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('server_ip is not set');
        $this->lists('')->check();
    }

    public function test_an_empty_zone_list_checks_nothing_and_a_duplicate_zone_is_checked_once(): void
    {
        $this->assertSame([], $this->lists('192.0.2.10', [])->check());
        $this->assertSame(['bl.spamcop.net'], array_keys($this->lists('192.0.2.10', ['bl.spamcop.net', 'bl.spamcop.net'])->check()));
    }

    public function test_only_listed_with_nothing_listed_looks_at_nothing(): void
    {
        $this->assertSame([], $this->lists('192.0.2.10', ['bl.spamcop.net', 'psbl.surriel.com'])->check(true));
        $this->assertNull($this->row('bl.spamcop.net'));
    }

    public function test_a_list_that_was_dropped_from_the_config_is_not_rechecked_even_if_it_once_listed_us(): void
    {
        $this->answer('10.2.0.192.bl.spamcop.net', ['127.0.0.2']);
        $this->lists()->check();
        $this->assertSame([], $this->lists('192.0.2.10', ['psbl.surriel.com'])->check(true));
    }

    public function test_an_ipv6_address_is_looked_up_as_nibbles_without_the_arpa_suffix(): void
    {
        $this->assertSame('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.8.b.d.0.1.0.0.2', Blocklists::reverseIp('2001:db8::1'));
        $this->assertSame('4.3.2.1', Blocklists::reverseIp('1.2.3.4'));
        $name = Blocklists::reverseIp('2001:db8::1') . '.bl.spamcop.net';
        $this->answer($name, ['127.0.0.2']);
        $this->assertSame('listed', $this->lists('2001:db8::1')->check()['bl.spamcop.net']['status']);
    }

    // ---- Spamhaus ----

    public function test_the_spamhaus_zone_is_queried_under_the_key_and_shown_under_the_plain_name(): void
    {
        $this->answer('key123.' . 'zen.dq.spamhaus.net', 'nxdomain');
        $this->answer('10.2.0.192.key123.zen.dq.spamhaus.net', ['127.0.0.4']);
        $l = $this->lists('192.0.2.10', [], 'key123');
        $this->assertTrue($l->usesSpamhaus());
        $r = $l->check();
        $this->assertSame(['zen.dq.spamhaus.net'], array_keys($r));
        $this->assertStringContainsString('XBL', $r['zen.dq.spamhaus.net']['reason']);
        $this->assertNotNull($this->row('zen.dq.spamhaus.net'));
        $this->assertStringNotContainsString('key123', json_encode($this->db->all('SELECT * FROM blocklist_checks')));
        $this->assertStringContainsString('check.spamhaus.org', $this->emails()[0]);
        $this->assertStringNotContainsString('key123', $this->emails()[0]);
    }

    public function test_without_a_key_spamhaus_is_not_asked(): void
    {
        $this->assertFalse($this->lists()->usesSpamhaus());
        $this->assertArrayNotHasKey('zen.dq.spamhaus.net', $this->lists()->check());
    }

    // ---- reasons ----

    /** @return array<string, array{string, string, string}> */
    public static function reasons(): array
    {
        return [
            'spamhaus sbl' => ['zen.dq.spamhaus.net', '127.0.0.2', 'SBL: a known spam source'],
            'spamhaus css' => ['zen.dq.spamhaus.net', '127.0.0.3', 'CSS'],
            'spamhaus drop' => ['zen.dq.spamhaus.net', '127.0.0.9', 'DROP'],
            'spamhaus pbl' => ['zen.dq.spamhaus.net', '127.0.0.10', 'PBL (ISP)'],
            'spamhaus pbl 2' => ['zen.dq.spamhaus.net', '127.0.0.11', 'PBL (Spamhaus)'],
            'spamhaus unknown code' => ['zen.dq.spamhaus.net', '127.0.0.99', 'Listed (answer 127.0.0.99)'],
            'dronebl vpn' => ['dnsbl.dronebl.org', '127.0.0.19', 'abused VPN'],
            'dronebl unknown code' => ['dnsbl.dronebl.org', '127.0.0.2', 'Listed (answer 127.0.0.2)'],
            'barracuda' => ['b.barracudacentral.org', '127.0.0.2', 'Barracuda'],
            'barracuda other code' => ['b.barracudacentral.org', '127.0.0.3', 'Listed (answer 127.0.0.3)'],
            'spamcop' => ['bl.spamcop.net', '127.0.0.2', 'SpamCop'],
            'psbl' => ['psbl.surriel.com', '127.0.0.2', 'Passive Spam Block List'],
            'a list we do not know' => ['other.example.net', '127.0.0.2', 'Listed (answer 127.0.0.2)'],
            'a known list with the wrong list codes' => ['bl.spamcop.net', '127.0.0.19', 'Listed (answer 127.0.0.19)'],
        ];
    }

    #[DataProvider('reasons')]
    public function test_reason_text_is_per_list_and_per_code(string $zone, string $code, string $contains): void
    {
        $this->assertStringContainsString($contains, Blocklists::reason($zone, $code));
    }

    // ---- the alert ----

    public function test_a_custom_removal_link_beats_the_default_and_a_list_with_neither_gets_a_generic_line(): void
    {
        $this->answer('10.2.0.192.bl.spamcop.net', ['127.0.0.2']);
        $this->answer('10.2.0.192.unknown.example.net', ['127.0.0.2']);
        $this->lists('192.0.2.10', ['bl.spamcop.net', 'unknown.example.net'], '', ['bl.spamcop.net' => 'https://mine.example.net/remove'])->check();
        [$spamcop, $unknown] = $this->emails();
        $this->assertStringContainsString('https://mine.example.net/remove', $spamcop);
        $this->assertStringNotContainsString('spamcop.net/bl.shtml', $spamcop);
        $this->assertStringContainsString("see the list operator's site", $unknown);
    }

    public function test_the_alert_names_the_address_the_answer_and_every_next_step(): void
    {
        $this->answer('10.2.0.192.psbl.surriel.com', ['127.0.0.2']);
        $this->lists('192.0.2.10', ['psbl.surriel.com'])->check();
        $mail = $this->emails()[0];
        foreach (['192.0.2.10', 'answer 127.0.0.2', 'https://psbl.org/remove', 'Next steps', 'blocklist:status'] as $needle) {
            $this->assertStringContainsString($needle, $mail);
        }
    }
}
