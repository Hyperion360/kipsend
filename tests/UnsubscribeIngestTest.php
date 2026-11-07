<?php // tests/UnsubscribeIngestTest.php
namespace App\Tests;
use App\Mail\{Suppressions, UnsubscribeIngest, UnsubscribeTokens};
use App\Tests\Ops\OpsTestCase;

/** The mailto: half of List-Unsubscribe: mail to unsubscribe+<token>@<bounce domain>. */
final class UnsubscribeIngestTest extends OpsTestCase
{
    private UnsubscribeTokens $tokens;
    private UnsubscribeIngest $ingest;
    private string $pid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokens = new UnsubscribeTokens('test-secret', 'https://send.example.com');
        $this->ingest = new UnsubscribeIngest($this->db, new Suppressions($this->db), $this->tokens);
        $id = $this->msg($this->stamp(-60), 'delivered', null, 1, 'reader@dest.test');
        $this->pid = $this->db->one('SELECT public_id FROM messages WHERE id = ?', [$id])['public_id'];
    }

    private function to(string $token, string $local = 'unsubscribe'): string { return "$local+$token@bounces.example.com"; }

    private function reason(): ?string { return (new Suppressions($this->db))->among(['reader@dest.test'])['reader@dest.test'] ?? null; }

    public function test_a_valid_token_suppresses_the_recipient_and_emits_the_event(): void
    {
        $this->assertSame('recorded', $this->ingest->handle($this->to($this->tokens->sign($this->pid))));
        $this->assertSame('unsubscribe', $this->reason());
        $row = $this->db->one('SELECT * FROM suppressions WHERE email = ?', ['reader@dest.test']);
        $this->assertSame('mailto', $row['source']);
        $this->assertNull($row['expires_at']);
        $ev = $this->db->all("SELECT payload FROM webhook_events WHERE event = 'suppression.added'");
        $this->assertCount(1, $ev);
        $data = json_decode($ev[0]['payload'], true)['data'];
        $this->assertSame(['reader@dest.test', 'unsubscribe', 'mailto', 'example.com'], [$data['email'], $data['reason'], $data['source'], $data['domain']]);
    }

    public function test_the_short_alias_envelope_forms_and_uppercase_work(): void
    {
        $t = $this->tokens->sign($this->pid);
        $this->assertSame('recorded', $this->ingest->handle('<' . strtoupper($this->to($t, 'unsub')) . '>'));
        $this->assertSame('unsubscribe', $this->reason());
    }

    public function test_a_repeat_is_harmless_and_emits_once(): void
    {
        $to = $this->to($this->tokens->sign($this->pid));
        $this->ingest->handle($to);
        $this->assertSame('recorded', $this->ingest->handle($to));
        $this->assertSame(1, (int) $this->db->one("SELECT COUNT(*) n FROM webhook_events WHERE event = 'suppression.added'")['n']);
    }

    public function test_a_complaint_is_not_downgraded_and_emits_nothing(): void
    {
        (new Suppressions($this->db))->addPermanent('reader@dest.test', 'complaint', 'arf');
        $this->ingest->handle($this->to($this->tokens->sign($this->pid)));
        $this->assertSame('complaint', $this->reason());
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM webhook_events')['n']);
    }

    public function test_forged_or_odd_tokens_do_nothing(): void
    {
        $good = $this->tokens->sign($this->pid);
        $forged = (new UnsubscribeTokens('other-secret'))->sign($this->pid);
        $unknown = $this->tokens->sign('msg_' . str_repeat('a', 24));
        foreach ([$this->to($forged), $this->to($unknown), $this->to(substr($good, 0, 44)), 'bounce+' . $this->pid . '@bounces.example.com', ''] as $to) {
            $this->assertStringStartsWith('ignored', $this->ingest->handle($to), $to);
        }
        $this->assertNull($this->reason());
    }

    public function test_without_a_secret_nothing_is_recorded(): void
    {
        $ingest = new UnsubscribeIngest($this->db, new Suppressions($this->db), new UnsubscribeTokens(null));
        $this->assertSame('ignored: unsubscribe is not configured', $ingest->handle($this->to($this->tokens->sign($this->pid))));
    }

    /** Runs bin/ingest-unsubscribe for real, feeding a fixture .eml on stdin. */
    private function runBin(string $dir, string $recipient, string $fixture, string $secret = 'bin-secret'): int
    {
        $stdin = (string) file_get_contents(__DIR__ . "/fixtures/$fixture");
        $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/ingest-unsubscribe', $recipient], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['KIP_DATA_DIR' => $dir, 'KIPSEND_SECRET' => $secret, 'PATH' => (string) getenv('PATH')]);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        return proc_close($p);
    }

    public function test_the_script_handles_fixture_mail_with_any_body_and_exits_zero(): void
    {
        $dir = sys_get_temp_dir() . '/kipsend-unsub-bin-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $this->assertSame(0, $this->runBin($dir, 'unsubscribe+garbage@bounces.example.com', 'unsubscribe-mail-client.eml')); // creates and migrates the database
            $pdo = new \PDO('sqlite:' . $dir . '/data.sqlite');
            $pdo->exec("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01')");
            $pid = 'msg_' . str_repeat('1', 24);
            $pdo->exec("INSERT INTO messages (public_id, domain_id, message_id, from_email, to_email, subject, status, size, created_at, updated_at)
                VALUES ('$pid',1,'$pid@example.com','hi@example.com','reader@dest.test','s','delivered',1,'2026-11-07','2026-11-07')");
            $to = $this->to((new UnsubscribeTokens('bin-secret'))->sign($pid));

            $this->assertSame(0, $this->runBin($dir, $to, 'unsubscribe-hostile-body.eml'));
            $rows = $pdo->query('SELECT email, reason FROM suppressions')->fetchAll(\PDO::FETCH_ASSOC);
            $this->assertSame([['email' => 'reader@dest.test', 'reason' => 'unsubscribe']], $rows); // only the token's recipient, never the body's names
            $this->assertSame(0, $this->runBin($dir, $to, 'unsubscribe-mail-client.eml'));
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM suppressions')->fetchColumn());
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
            @rmdir($dir);
        }
    }
}
