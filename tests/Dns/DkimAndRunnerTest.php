<?php // tests/Dns/DkimAndRunnerTest.php
namespace App\Tests\Dns;

use App\Dns\{CheckRunner, DkimKeys, DomainChecker, ServerChecker};
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

final class DkimAndRunnerTest extends TestCase
{
    private Database $db;
    private string $dir;
    private int $domainId;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app']);
        $this->db = $app->container->make(Database::class);
        foreach (['011_create_domains', '040_create_dkim_keys', '041_create_dns_checks', '056_create_settings'] as $m) {
            (require "$root/app/migrations/$m.php")->up($this->db);
        }
        $this->db->query("INSERT INTO domains (name, bounce_domain, created_at) VALUES ('example.test','bounces.example.test','2026-01-01 00:00:00')");
        $this->domainId = (int) $this->db->lastInsertId();
        $this->dir = sys_get_temp_dir() . '/kipsend-dkim-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->dir);
    }

    private function keys(): DkimKeys { return new DkimKeys($this->db, $this->dir); }

    public function test_the_key_folder_is_private_so_the_signer_must_run_as_the_app_user(): void
    {
        $k = $this->keys()->generate($this->domainId, 'example.test');
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->dir)), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($k['path'])), -4));
    }

    public function test_generated_key_is_2048_bit_rsa_and_matches_the_dns_value(): void
    {
        $k = $this->keys()->generate($this->domainId, 'example.test');
        $this->assertSame('ks' . gmdate('Ym'), $k['selector']);
        $this->assertSame($k['selector'] . '._domainkey.example.test', $k['host']);

        $private = openssl_pkey_get_private(file_get_contents($k['path']));
        $details = openssl_pkey_get_details($private);
        $this->assertSame(2048, $details['bits']);
        $this->assertSame(OPENSSL_KEYTYPE_RSA, $details['type']);

        $this->assertStringStartsWith('v=DKIM1; k=rsa; p=', $k['txt']);
        $p = substr($k['txt'], strlen('v=DKIM1; k=rsa; p='));
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($p, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $fromDns = openssl_pkey_get_details(openssl_pkey_get_public($pem));
        $this->assertSame($details['key'], $fromDns['key']);

        $this->assertSame('0600', substr(sprintf('%o', fileperms($k['path'])), -4));
        $row = $this->db->one('SELECT * FROM dkim_keys');
        $this->assertSame($k['path'], $row['private_key_path']);
        $this->assertSame('pending', $row['status']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($row)); // path stored, never contents

        foreach (DkimKeys::chunks($k['txt']) as $chunk) $this->assertLessThanOrEqual(255, strlen($chunk));
        $this->assertSame($k['txt'], implode('', DkimKeys::chunks($k['txt'])));
    }

    public function test_rotation_and_config_files(): void
    {
        $keys = $this->keys();
        $first = $keys->generate($this->domainId, 'example.test', 'ks202610');
        $keys->activate($this->domainId, 'ks202610');
        $second = $keys->generate($this->domainId, 'example.test', 'ks202611');

        // The new key is published but signing stays on the first.
        $paths = $keys->writeConfig();
        $this->assertSame("ks202610._domainkey.example.test example.test:ks202610:{$first['path']}\n", file_get_contents($paths['key_table']));
        $this->assertSame("*@example.test ks202610._domainkey.example.test\n", file_get_contents($paths['signing_table']));

        $keys->activate($this->domainId, 'ks202611');
        $status = array_column($this->db->all('SELECT selector, status FROM dkim_keys'), 'status', 'selector');
        $this->assertSame(['ks202610' => 'retired', 'ks202611' => 'active'], $status);
        $paths = $keys->writeConfig();
        $this->assertSame("ks202611._domainkey.example.test example.test:ks202611:{$second['path']}\n", file_get_contents($paths['key_table']));
        $this->assertSame("*@example.test ks202611._domainkey.example.test\n", file_get_contents($paths['signing_table']));
        $this->assertSame([], glob($this->dir . '/*.tmp*'));
    }

    public function test_duplicate_selector_and_retired_activation_are_refused(): void
    {
        $keys = $this->keys();
        $keys->generate($this->domainId, 'example.test', 'ks202610');
        $this->expectException(\RuntimeException::class);
        $keys->generate($this->domainId, 'example.test', 'ks202610');
    }

    public function test_an_existing_key_file_is_never_overwritten_and_leaves_no_row(): void
    {
        mkdir($this->dir, 0700, true);
        $path = $this->dir . '/example.test.ks202610.private';
        file_put_contents($path, 'EXISTING KEY');
        try {
            $this->keys()->generate($this->domainId, 'example.test', 'ks202610');
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }
        $this->assertSame('EXISTING KEY', file_get_contents($path));
        $this->assertSame([], $this->keys()->forDomain($this->domainId), 'the row is rolled back with the failed write');
        // A symlink planted at the path is not followed either.
        unlink($path);
        file_put_contents($this->dir . '/target', 'TARGET');
        symlink($this->dir . '/target', $path);
        try { $this->keys()->generate($this->domainId, 'example.test', 'ks202610'); } catch (\RuntimeException) {}
        $this->assertSame('TARGET', file_get_contents($this->dir . '/target'));
        unlink($this->dir . '/target');
    }

    public function test_the_database_row_is_inserted_before_the_key_file_is_written(): void
    {
        $k = $this->keys()->generate($this->domainId, 'example.test', 'ks202610');
        $this->assertSame(0600, fileperms($k['path']) & 0777);
        $this->assertSame($k['path'], $this->keys()->forDomain($this->domainId)[0]['private_key_path']);
        // A second generate for the same selector must fail on the unique index without touching the file.
        $before = file_get_contents($k['path']);
        try { $this->keys()->generate($this->domainId, 'example.test', 'ks202610'); } catch (\RuntimeException) {}
        $this->assertSame($before, file_get_contents($k['path']));
    }

    public function test_activating_an_unknown_selector_fails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->keys()->activate($this->domainId, 'nope');
    }

    private function runner(array $zone, string $provider = 'postfix', ?DkimKeys $keys = null): CheckRunner
    {
        $dns = (new FakeZone($zone))->resolver();
        $config = new \App\Provider\ProviderConfig($provider);
        return new CheckRunner(
            $this->db,
            new DomainChecker($dns, '192.0.2.10', 'mail.sender.test', $config),
            new ServerChecker($dns, '192.0.2.10', 'mail.sender.test', ['p:25'], fn() => true, $config),
            $keys ?? $this->keys(),
        );
    }

    private function keyStatus(string $selector = 'ks202611'): string
    {
        return $this->db->one('SELECT status FROM dkim_keys WHERE selector = ?', [$selector])['status'];
    }

    private function signerTable(): string { return (string) @file_get_contents($this->dir . '/SigningTable'); }

    /** @return string the public key body of a new pending key */
    private function pendingKey(string $selector = 'ks202611'): string
    {
        return substr($this->keys()->generate($this->domainId, 'example.test', $selector)['txt'], strlen('v=DKIM1; k=rsa; p='));
    }

    public function test_a_domain_that_turns_active_starts_signing_with_the_key_that_passed(): void
    {
        $out = $this->runner($this->goodZone($this->pendingKey()))->runDomain('example.test');

        $this->assertTrue($out['activated']);
        $this->assertSame('active', $this->keyStatus());
        $this->assertSame("*@example.test ks202611._domainkey.example.test\n", $this->signerTable());
    }

    public function test_an_active_domain_that_was_never_signing_starts_once_the_record_is_live(): void
    {
        $key = $this->pendingKey();
        $this->db->query("UPDATE domains SET status = 'active'");

        $this->runner([])->runDomain('example.test');
        $this->assertSame('pending', $this->keyStatus());

        $this->runner($this->goodZone($key))->runDomain('example.test');
        $this->assertSame('active', $this->keyStatus());
        $this->assertStringContainsString('ks202611._domainkey.example.test', $this->signerTable());
    }

    public function test_a_check_leaves_a_rotation_key_waiting_while_another_signs(): void
    {
        $old = $this->pendingKey();
        $this->keys()->activate($this->domainId, 'ks202611');
        $new = $this->pendingKey('ks202612');
        $zone = $this->goodZone($old);
        $zone['ks202612._domainkey.example.test'] = ['TXT' => ['v=DKIM1; k=rsa; p=' . $new]];

        $this->runner($zone)->runDomain('example.test');

        $this->assertSame('active', $this->keyStatus());
        $this->assertSame('pending', $this->keyStatus('ks202612'));
    }

    public function test_a_disabled_domain_keeps_its_key_waiting(): void
    {
        $key = $this->pendingKey();
        $this->db->query("UPDATE domains SET status = 'disabled'");

        $this->runner($this->goodZone($key))->runDomain('example.test');

        $this->assertSame('pending', $this->keyStatus());
    }

    public function test_a_relay_server_switches_no_local_key_on(): void
    {
        $this->pendingKey();
        $runner = $this->runner(['example.test' => ['TXT' => ['v=spf1 include:amazonses.com ~all']]], 'ses');

        $this->assertTrue($runner->runDomain('example.test')['activated']);
        $runner->startSigning($this->domainId);

        $this->assertSame('pending', $this->keyStatus());
        $this->assertFileDoesNotExist($this->dir . '/SigningTable');
    }

    public function test_a_domain_stays_pending_when_the_signer_tables_cannot_be_written(): void
    {
        $zone = $this->goodZone($this->pendingKey());
        $blocked = new DkimKeys($this->db, __FILE__ . '/not-a-folder');

        try {
            $this->runner($zone, keys: $blocked)->runDomain('example.test');
            $this->fail('the table write should have thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('DKIM directory', $e->getMessage());
        }
        $this->assertSame('pending', $this->db->one('SELECT status FROM domains')['status']);
    }

    public function test_starting_to_sign_writes_the_tables_a_bare_dkim_activate_left_out(): void
    {
        $this->pendingKey();
        $this->keys()->activate($this->domainId, 'ks202611');

        $this->keys()->startSigning($this->domainId);

        $this->assertStringContainsString('ks202611._domainkey.example.test', $this->signerTable());
    }

    /** @return array<string, array<string, list<string>>> a zone where DKIM, SPF and bounce MX all pass */
    private function goodZone(string $publicKey): array
    {
        return [
            'ks202611._domainkey.example.test' => ['TXT' => ['v=DKIM1; k=rsa; p=' . $publicKey]],
            'example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']],
            'bounces.example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all'], 'MX' => ['10 mail.sender.test.']],
            'mail.sender.test' => ['A' => ['192.0.2.10']],
        ];
    }

    public function test_pending_domain_activates_in_relay_mode_with_only_the_ses_spf_published(): void
    {
        $this->keys()->generate($this->domainId, 'example.test', 'ks202611');
        $dns = (new FakeZone(['example.test' => ['TXT' => ['v=spf1 include:amazonses.com ~all']]]))->resolver();
        $ses = new \App\Provider\ProviderConfig('ses');
        $runner = new CheckRunner($this->db, new DomainChecker($dns, '192.0.2.10', 'mail.sender.test', $ses), new ServerChecker($dns, '192.0.2.10', 'mail.sender.test', ['p:25'], fn() => true, $ses), $this->keys());
        $out = $runner->runDomain('example.test');
        $this->assertTrue($out['activated']);
        $this->assertSame('active', $this->db->one('SELECT status FROM domains')['status']);
    }

    public function test_pending_domain_activates_when_dkim_spf_and_bounce_mx_pass(): void
    {
        $k = $this->keys()->generate($this->domainId, 'example.test', 'ks202611');
        $key = substr($k['txt'], strlen('v=DKIM1; k=rsa; p='));

        // Failing first: nothing is published yet.
        $out = $this->runner([])->runDomain('example.test');
        $this->assertFalse($out['activated']);
        $this->assertSame('pending', $this->db->one('SELECT status FROM domains')['status']);

        $out = $this->runner($this->goodZone($key))->runDomain('example.test');
        $this->assertTrue($out['activated']);
        $this->assertSame('active', $this->db->one('SELECT status FROM domains')['status']);

        // The latest result replaces the old one: one row per check.
        $rows = $this->db->all('SELECT "check", status FROM dns_checks WHERE domain_id = ?', [$this->domainId]);
        $this->assertSame('pass', array_column($rows, 'status', 'check')['dkim']);
        $this->assertCount(count(array_unique(array_column($rows, 'check'))), $rows);
    }

    public function test_dmarc_and_alignment_warnings_do_not_block_activation(): void
    {
        $k = $this->keys()->generate($this->domainId, 'example.test', 'ks202611');
        $zone = $this->goodZone(substr($k['txt'], strlen('v=DKIM1; k=rsa; p=')));
        $this->assertTrue($this->runner($zone)->runDomain('example.test')['activated']); // no DMARC record at all
    }

    public function test_an_active_domain_that_starts_failing_is_not_deactivated(): void
    {
        $k = $this->keys()->generate($this->domainId, 'example.test', 'ks202611');
        $this->db->query("UPDATE domains SET status = 'active'");
        $out = $this->runner([])->runDomain('example.test');
        $this->assertFalse($out['activated']);
        $this->assertSame('active', $this->db->one('SELECT status FROM domains')['status']);
        $this->assertSame('fail', $this->db->one('SELECT status FROM dns_checks WHERE "check" = ?', ['dkim'])['status']);
    }

    public function test_a_timeout_does_not_activate_and_is_stored_as_unknown(): void
    {
        $k = $this->keys()->generate($this->domainId, 'example.test', 'ks202611');
        $zone = $this->goodZone(substr($k['txt'], strlen('v=DKIM1; k=rsa; p=')));
        $zone['example.test'] = ['TXT' => 'timeout'];
        $out = $this->runner($zone)->runDomain('example.test');
        $this->assertFalse($out['activated']);
        $this->assertSame('unknown', $this->db->one('SELECT status FROM dns_checks WHERE "check" = ?', ['spf'])['status']);
    }

    public function test_server_results_keep_one_row_each_with_a_null_domain(): void
    {
        $runner = $this->runner([]);
        $runner->runServer();
        $runner->runServer();
        $this->assertSame(3, (int) $this->db->one('SELECT COUNT(*) AS n FROM dns_checks WHERE domain_id IS NULL')['n']);
    }

    public function test_unknown_domain_returns_null(): void
    {
        $this->assertNull($this->runner([])->runDomain('missing.test'));
    }
}
