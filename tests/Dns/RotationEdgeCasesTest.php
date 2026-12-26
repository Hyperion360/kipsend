<?php // tests/Dns/RotationEdgeCasesTest.php
namespace App\Tests\Dns;

use App\Dns\{CheckRunner, DkimKeys, DomainChecker, Rotation, ServerChecker};
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

/** The two rotation steps: when a new key may be made, when it may start signing, and what stays in place if it may not. */
final class RotationEdgeCasesTest extends TestCase
{
    private Database $db;
    private string $dir;
    private int $domainId;
    private DkimKeys $keys;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app']);
        $this->db = $app->container->make(Database::class);
        foreach (['011_create_domains', '040_create_dkim_keys', '041_create_dns_checks', '056_create_settings'] as $m) {
            (require "$root/app/migrations/$m.php")->up($this->db);
        }
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.test','bounces.example.test','active','2026-01-01 00:00:00')");
        $this->domainId = (int) $this->db->lastInsertId();
        $this->dir = sys_get_temp_dir() . '/kipsend-rot-' . bin2hex(random_bytes(4));
        $this->keys = new DkimKeys($this->db, $this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    private function rotation(?array $zone = null): Rotation
    {
        $runner = null;
        if ($zone !== null) {
            $dns = (new FakeZone($zone))->resolver();
            $runner = new CheckRunner($this->db, new DomainChecker($dns, '192.0.2.10', 'mail.sender.test'), new ServerChecker($dns, '192.0.2.10', 'mail.sender.test', ['p:25'], fn() => true), $this->keys);
        }
        return new Rotation($this->db, $this->keys, $runner);
    }

    /** @return array<string, list<string>> a zone publishing every key the database holds */
    private function zoneWithAllKeys(): array
    {
        $zone = [];
        foreach ($this->keys->forDomain($this->domainId) as $k) {
            $zone["{$k['selector']}._domainkey.example.test"] = ['TXT' => ['v=DKIM1; k=rsa; p=' . $k['public_key']]];
        }
        return $zone;
    }

    private function statuses(): array { return array_column($this->db->all('SELECT selector, status FROM dkim_keys ORDER BY id'), 'status', 'selector'); }

    // ---- generate ----

    public function test_generate_for_an_unknown_domain_is_refused(): void
    {
        $r = $this->rotation()->generate(999);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('no longer exists', $r['message']);
    }

    public function test_generate_makes_a_pending_key_named_for_this_month_and_says_what_to_do_next(): void
    {
        $r = $this->rotation()->generate($this->domainId);
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString(DkimKeys::defaultSelector(), $r['message']);
        $this->assertSame([DkimKeys::defaultSelector() => 'pending'], $this->statuses());
    }

    public function test_generate_refuses_while_a_key_is_waiting_even_when_another_is_active(): void
    {
        $this->keys->generate($this->domainId, 'example.test', 'ks1');
        $this->keys->activate($this->domainId, 'ks1');
        $this->keys->generate($this->domainId, 'example.test', 'ks2');
        $r = $this->rotation()->generate($this->domainId);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('ks2', $r['message']);
        $this->assertCount(2, $this->statuses());
    }

    public function test_generate_walks_the_suffixes_when_the_month_already_has_keys(): void
    {
        $base = DkimKeys::defaultSelector();
        $this->keys->generate($this->domainId, 'example.test', $base);
        $this->keys->activate($this->domainId, $base);
        $r = $this->rotation()->generate($this->domainId);
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString($base . 'b', $r['message']);

        $this->keys->activate($this->domainId, $base . 'b');
        $this->assertTrue($this->rotation()->generate($this->domainId)['ok']);
        $this->assertArrayHasKey($base . 'c', $this->statuses());
    }

    public function test_generate_gives_up_after_five_keys_in_one_month_without_creating_a_sixth(): void
    {
        $base = DkimKeys::defaultSelector();
        foreach (['', 'b', 'c', 'd', 'e'] as $suffix) {
            $this->keys->generate($this->domainId, 'example.test', $base . $suffix);
            $this->keys->activate($this->domainId, $base . $suffix);
        }
        $r = $this->rotation()->generate($this->domainId);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Too many keys', $r['message']);
        $this->assertCount(5, $this->statuses());
    }

    public function test_a_taken_selector_in_the_middle_of_the_walk_is_skipped(): void
    {
        $base = DkimKeys::defaultSelector();
        foreach (['', 'b'] as $suffix) {
            $this->keys->generate($this->domainId, 'example.test', $base . $suffix);
            $this->keys->activate($this->domainId, $base . $suffix);
        }
        $this->assertStringContainsString($base . 'c', $this->rotation()->generate($this->domainId)['message']);
    }

    public function test_a_failure_other_than_a_taken_selector_is_reported_not_retried(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir . '/blocker', 'a file');
        $rot = new Rotation($this->db, new DkimKeys($this->db, $this->dir . '/blocker/keys'), null);
        set_error_handler(fn() => true);
        try { $r = $rot->generate($this->domainId); } finally { restore_error_handler(); }
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Cannot create the DKIM directory', $r['message']);
        $this->assertSame([], $this->statuses());
    }

    public function test_generate_drops_the_stale_next_key_verdict_but_keeps_the_others(): void
    {
        foreach (['dkim', 'dkim_next', 'spf'] as $check) {
            $this->db->query("INSERT INTO dns_checks (domain_id, \"check\", status, message, checked_at) VALUES (?,?,'pass','m','2026-01-01 00:00:00')", [$this->domainId, $check]);
        }
        $this->assertTrue($this->rotation()->generate($this->domainId)['ok']);
        $this->assertSame(['dkim', 'spf'], array_column($this->db->all('SELECT "check" FROM dns_checks ORDER BY "check"'), 'check'));
    }

    // ---- activate ----

    public function test_activate_for_an_unknown_domain_or_with_nothing_pending_is_refused_in_that_order(): void
    {
        $this->assertStringContainsString('no longer exists', $this->rotation([])->activate(999)['message']);
        $r = $this->rotation([])->activate($this->domainId);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('no new key waiting', $r['message']);
    }

    public function test_activate_without_a_dns_checker_says_the_server_is_not_configured_and_changes_nothing(): void
    {
        $this->keys->generate($this->domainId, 'example.test', 'ks1');
        $r = $this->rotation(null)->activate($this->domainId);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not configured', $r['message']);
        $this->assertSame(['ks1' => 'pending'], $this->statuses());
        $this->assertFileDoesNotExist($this->dir . '/KeyTable');
    }

    public function test_the_missing_pending_key_is_reported_before_the_missing_checker(): void
    {
        $this->assertStringContainsString('no new key waiting', $this->rotation(null)->activate($this->domainId)['message']);
    }

    public function test_a_first_key_activates_once_its_record_is_live_and_writes_the_signer_tables(): void
    {
        $this->keys->generate($this->domainId, 'example.test', 'ks1');
        $r = $this->rotation($this->zoneWithAllKeys())->activate($this->domainId);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertStringContainsString('ks1 is now the signing key', $r['message']);
        $this->assertSame(['ks1' => 'active'], $this->statuses());
        $this->assertStringContainsString('ks1._domainkey.example.test', file_get_contents($this->dir . '/KeyTable'));
    }

    public function test_a_key_whose_record_is_missing_stays_pending_and_the_reason_is_shown(): void
    {
        $this->keys->generate($this->domainId, 'example.test', 'ks1');
        $r = $this->rotation([])->activate($this->domainId);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not live in DNS yet', $r['message']);
        $this->assertStringContainsString('No DKIM record found', $r['message']);
        $this->assertSame(['ks1' => 'pending'], $this->statuses());
        $this->assertFileDoesNotExist($this->dir . '/KeyTable');
    }

    public function test_a_record_holding_a_different_key_does_not_activate(): void
    {
        $this->keys->generate($this->domainId, 'example.test', 'ks1');
        $r = $this->rotation(['ks1._domainkey.example.test' => ['TXT' => ['v=DKIM1; p=SOMEONEELSE']]])->activate($this->domainId);
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('different', $r['message']);
        $this->assertSame(['ks1' => 'pending'], $this->statuses());
    }

    public function test_a_lookup_that_times_out_does_not_activate(): void
    {
        $this->keys->generate($this->domainId, 'example.test', 'ks1');
        $r = $this->rotation(['ks1._domainkey.example.test' => ['TXT' => 'timeout']])->activate($this->domainId);
        $this->assertFalse($r['ok']);
        $this->assertSame(['ks1' => 'pending'], $this->statuses());
    }

    public function test_rotating_checks_the_new_key_not_the_old_one_and_overlaps_until_the_switch(): void
    {
        $this->keys->generate($this->domainId, 'example.test', 'ks1');
        $this->keys->activate($this->domainId, 'ks1');
        $this->keys->generate($this->domainId, 'example.test', 'ks2');
        // Only the OLD key is published: the new one must not be switched on.
        $oldOnly = ['ks1._domainkey.example.test' => $this->zoneWithAllKeys()['ks1._domainkey.example.test']];
        $r = $this->rotation($oldOnly)->activate($this->domainId);
        $this->assertFalse($r['ok']);
        $this->assertSame(['ks1' => 'active', 'ks2' => 'pending'], $this->statuses(), 'signing stays on the old key');

        $r = $this->rotation($this->zoneWithAllKeys())->activate($this->domainId);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertStringContainsString('Keep the old DKIM record published', $r['message']);
        $this->assertSame(['ks1' => 'retired', 'ks2' => 'active'], $this->statuses());
        $table = file_get_contents($this->dir . '/KeyTable');
        $this->assertStringContainsString('ks2._domainkey.example.test', $table);
        $this->assertStringNotContainsString('ks1._domainkey', $table);
    }

    public function test_after_a_switch_the_new_keys_verdict_becomes_the_main_dkim_verdict(): void
    {
        $this->keys->generate($this->domainId, 'example.test', 'ks1');
        $this->keys->activate($this->domainId, 'ks1');
        $this->keys->generate($this->domainId, 'example.test', 'ks2');
        $this->rotation($this->zoneWithAllKeys())->activate($this->domainId);
        $rows = $this->db->all('SELECT "check", status, message FROM dns_checks WHERE "check" LIKE \'dkim%\' AND domain_id = ?', [$this->domainId]);
        $this->assertSame(['dkim'], array_column($rows, 'check'), 'no dkim_next row is left behind');
        $this->assertSame('pass', $rows[0]['status']);
        $this->assertStringContainsString('ks2._domainkey', $rows[0]['message']);
    }
}
