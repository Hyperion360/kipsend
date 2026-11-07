<?php // tests/Ops/QueueSizeTest.php
namespace App\Tests\Ops;
use App\Ops\QueueSize;
use PHPUnit\Framework\TestCase;

final class QueueSizeTest extends TestCase
{
    private function depth(callable $shell): ?int { return (new QueueSize('postqueue', \Closure::fromCallable($shell)))->count(); }

    public function test_it_counts_one_json_line_per_queued_message(): void
    {
        $this->assertSame(2, $this->depth(fn () => ['code' => 0, 'out' => "{\"queue_id\":\"A\"}\n\n{\"queue_id\":\"B\"}\n"]));
        $this->assertSame(0, $this->depth(fn () => ['code' => 0, 'out' => '']));
    }

    public function test_it_asks_for_json_output(): void
    {
        $argv = null;
        $this->depth(function (array $a) use (&$argv) { $argv = $a; return ['code' => 0, 'out' => '']; });
        $this->assertSame(['postqueue', '-j'], $argv);
    }

    public function test_it_never_throws_and_says_unknown_when_it_cannot_tell(): void
    {
        $this->assertNull($this->depth(fn () => throw new \RuntimeException('no binary')));
        $this->assertNull($this->depth(fn () => ['code' => 1, 'out' => '']));
        $this->assertNull($this->depth(fn () => ['code' => 0, 'out' => "Mail queue is empty\n"]));
        $this->assertNull($this->depth(fn () => ['code' => 0, 'out' => "{broken\n"]));
    }

    public function test_the_real_shell_helper_reports_a_missing_binary_as_unknown(): void
    {
        $this->assertNull((new QueueSize('/nonexistent/postqueue'))->count());
    }

    public function test_a_reading_is_reused_for_sixty_seconds_then_refreshed(): void
    {
        $db = $this->db();
        $now = 1000;
        $calls = 0;
        $depth = 3;
        $q = new QueueSize('postqueue', function () use (&$calls, &$depth): array {
            $calls++;
            return ['code' => 0, 'out' => str_repeat("{\"queue_id\":\"A\"}\n", $depth)];
        }, new \App\Ops\Settings($db), function () use (&$now): int { return $now; });

        $this->assertSame(3, $q->count());
        $depth = 9;
        $now += 59;
        $this->assertSame(3, $q->count(), 'still fresh');
        $this->assertSame(1, $calls);
        $now += 1;
        $this->assertSame(9, $q->count(), 'sixty seconds old, asked again');
        $this->assertSame(2, $calls);
    }

    public function test_a_failed_reading_is_not_cached(): void
    {
        $db = $this->db();
        $ok = false;
        $calls = 0;
        $q = new QueueSize('postqueue', function () use (&$ok, &$calls): array { $calls++; return $ok ? ['code' => 0, 'out' => ''] : ['code' => 1, 'out' => '']; }, new \App\Ops\Settings($db), fn() => 1000);
        $this->assertNull($q->count());
        $ok = true;
        $this->assertSame(0, $q->count(), 'the next call tries again at once');
        $this->assertSame(2, $calls);
    }

    public function test_a_garbled_or_future_cache_entry_is_ignored(): void
    {
        $db = $this->db();
        $settings = new \App\Ops\Settings($db);
        $q = new QueueSize('postqueue', fn() => ['code' => 0, 'out' => ''], $settings, fn() => 1000);
        foreach (['junk', '5@', '5@2000'] as $bad) {
            $settings->set('queue_size', $bad);
            $this->assertSame(0, $q->count(), $bad);
        }
    }

    private function db(): \Kip\Database
    {
        $app = new \Kip\App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app']);
        $db = $app->container->make(\Kip\Database::class);
        (require dirname(__DIR__, 2) . '/app/migrations/056_create_settings.php')->up($db);
        return $db;
    }
}
