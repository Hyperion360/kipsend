<?php // tests/KipCliTest.php
use PHPUnit\Framework\TestCase;

/** The first-run path from the README: `bin/kip migrate`, then `bin/kip user:create`. */
final class KipCliTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kip-cli-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        [$code, $out] = $this->kip(['migrate']);
        $this->assertSame(0, $code, $out);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) unlink($f);
        rmdir($this->dir);
    }

    /** @return array{int,string} exit code and combined output */
    private function kip(array $args, string $stdin = ''): array
    {
        $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/kip', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['KIP_DATA_DIR' => $this->dir, 'PATH' => getenv('PATH')]);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    /** @return list<array<string,mixed>> */
    private function users(): array
    {
        $db = new PDO('sqlite:' . $this->dir . '/data.sqlite');
        return $db->query('SELECT * FROM users')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function test_an_admin_is_created_with_a_hashed_password_and_only_once(): void
    {
        [$code, $out] = $this->kip(['user:create', 'you@example.test', 'a-long-password', '--admin']);

        $this->assertSame(0, $code, $out);
        [$user] = $this->users();
        $this->assertSame('you@example.test', $user['email']);
        $this->assertSame(1, (int) $user['is_admin']);
        $this->assertNotContains('a-long-password', $user);

        [$code, $out] = $this->kip(['user:create', 'you@example.test', 'a-long-password']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('already exists', $out);
        $this->assertCount(1, $this->users());
    }

    public function test_the_password_can_come_from_standard_input_so_it_stays_out_of_shell_history(): void
    {
        [$code, $out] = $this->kip(['user:create', 'you@example.test'], "typed-not-argued\n");

        $this->assertSame(0, $code, $out);
        $this->assertSame(0, (int) $this->users()[0]['is_admin']);
        $this->assertStringNotContainsString('typed-not-argued', $out);
    }

    public function test_a_short_or_guessable_password_or_a_missing_email_creates_nobody(): void
    {
        foreach ([['user:create', 'you@example.test', 'fourteen-chars'], ['user:create', 'robin@example.test', 'robinrobinrobin1'], ['user:create']] as $args) {
            [$code, $out] = $this->kip($args);
            $this->assertSame(1, $code, $out);
        }
        $this->assertSame([], $this->users());
    }
}
