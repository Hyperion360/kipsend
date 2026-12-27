<?php // tests/Ops/SenderDomainsTest.php
namespace App\Tests\Ops;
use App\Dns\DkimKeys;
use App\Mail\{BounceDomains, SenderDomains};
use App\Ops\Services;
use App\Tests\Dns\FakeZone;
use Kip\Database;

/** The domains a login on port 587 may send as: the app writes the list, the root helper applies it. */
final class SenderDomainsTest extends OpsTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->spool . '/postfix';
    }

    private function add(string $name, string $status, string $key = 'active'): int
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES (?,?,?,'2026-01-01 00:00:00')", [$name, "bounces.$name", $status]);
        $id = (int) $this->db->lastInsertId();
        if ($key !== '') {
            $this->db->query("INSERT INTO dkim_keys (domain_id, selector, private_key_path, public_key, status, created_at) VALUES (?,'s1','/k','p',?,'2026-01-01 00:00:00')", [$id, $key]);
        }
        return $id;
    }

    private function services(array $kipsend = [], array $zone = []): Services
    {
        return new Services($this->db, ['kipsend' => $kipsend + [
            'postfix_dir' => $this->dir, 'dkim_dir' => $this->spool . '/dkim', 'server_ip' => '192.0.2.10', 'helo_name' => 'mail.sender.test',
        ]], ['clock' => fn() => $this->now, 'resolver' => (new FakeZone($zone))->resolver(), 'probe' => fn() => true]);
    }

    private function listed(): string { return (string) @file_get_contents($this->dir . '/' . SenderDomains::FILE); }

    public function test_no_change_can_land_between_reading_a_domain_list_and_writing_it(): void
    {
        // A turn-off landing there was overwritten by the older list until the next hourly run.
        $file = $this->spool . '/lock.sqlite';
        $db = new Database('sqlite:' . $file);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($db);
        $other = new \PDO('sqlite:' . $file);
        $other->exec('PRAGMA busy_timeout = 0');
        $change = "INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('%s.test','bounces.%s.test','active','2026-01-01 00:00:00')";

        foreach ([new SenderDomains($db, $this->dir, false), new BounceDomains($db, $this->dir)] as $n => $list) {
            $refused = null;
            $db->onQuery(function (string $sql) use ($other, $change, $n, &$refused): void {
                if (!str_contains($sql, 'FROM domains')) return;
                try { $other->exec(sprintf($change, "during$n", "during$n")); $refused = false; }
                catch (\PDOException) { $refused = true; }
            });
            $list->write();
            $db->onQuery(static fn () => null);
            $this->assertTrue($refused, $list::class);
            // The lock is let go once the file is written.
            $this->assertSame(1, $other->exec(sprintf($change, "after$n", "after$n")));
        }
    }

    public function test_the_hourly_job_lists_the_domains_that_are_on_and_have_a_key_signing(): void
    {
        // The fixture's example.com is on and has no key, so mail from it would leave unsigned.
        $this->add('zeta.test', 'active');
        $this->add('alpha.test', 'active');
        $this->add('waiting.test', 'active', 'pending');
        $this->add('not-on-yet.test', 'pending');
        $this->add('switched-off.test', 'disabled');
        $paused = $this->add('paused.test', 'active');
        $this->db->query('UPDATE domains SET paused_at = ? WHERE id = ?', [$this->stamp(), $paused]);

        $job = $this->services()->tasks()['hourly']['sender_domains'];

        $this->assertSame('3 domains, file rewritten', $job());
        $this->assertSame("alpha.test\npaused.test\nzeta.test\n", $this->listed());
        $this->assertSame('3 domains, file unchanged', $job());
    }

    public function test_a_relay_signs_with_its_own_keys_so_every_domain_that_is_on_is_listed(): void
    {
        $this->add('zeta.test', 'active', '');
        $this->add('switched-off.test', 'disabled', '');

        $this->services(['provider' => 'ses'])->senderDomainsSync();

        $this->assertSame("example.com\nzeta.test\n", $this->listed());
    }

    public function test_without_a_postfix_dir_nothing_is_written(): void
    {
        $this->assertSame('skipped, postfix_dir not set', $this->services(['postfix_dir' => ''])->senderDomainsSync());
    }

    public function test_a_domain_switched_on_by_its_checks_is_listed_at_once(): void
    {
        $id = $this->add('example.test', 'pending', '');
        $key = (new DkimKeys($this->db, $this->spool . '/dkim'))->generate($id, 'example.test', 'ks202611');
        $zone = [
            'ks202611._domainkey.example.test' => ['TXT' => [$key['txt']]],
            'example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all']],
            'bounces.example.test' => ['TXT' => ['v=spf1 ip4:192.0.2.10 -all'], 'MX' => ['10 mail.sender.test.']],
            'mail.sender.test' => ['A' => ['192.0.2.10']],
        ];

        $this->assertTrue($this->services(zone: $zone)->checkRunner()->runDomain('example.test')['activated']);

        $this->assertSame("example.test\n", $this->listed());
    }

    public function test_the_command_line_keeps_the_list_up_to_date(): void
    {
        $data = $this->spool . '/data';
        mkdir($data);
        $run = function (string ...$args) use ($data): string {
            $p = proc_open(array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/kipsend'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes, null, ['KIP_DATA_DIR' => $data, 'PATH' => getenv('PATH')]);
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($p), $out);
            return $out;
        };
        $list = "$data/postfix/" . SenderDomains::FILE;

        // A domain that is on but has no key signing yet, as after moving off a relay.
        $run('domain:add', 'old.example.org');
        // Adding a domain also lists its bounce address, so reports for it are accepted at once.
        $this->assertSame("bounces.old.example.org\n", file_get_contents("$data/postfix/kipsend-bounce-domains"));
        $run('dkim:generate', 'old.example.org', 'ks202611');
        (new \PDO("sqlite:$data/data.sqlite"))->exec("UPDATE domains SET status = 'active'");
        $this->assertStringContainsString('0 domains', $run('senders:sync'));

        $run('dkim:activate', 'old.example.org', 'ks202611');
        $this->assertSame("old.example.org\n", file_get_contents($list));

        $run('domain:add', 'new.example.org');
        $run('dkim:generate', 'new.example.org', 'ks202611');
        $run('domain:activate', 'new.example.org');
        $this->assertSame("new.example.org\nold.example.org\n", file_get_contents($list));
    }
}
