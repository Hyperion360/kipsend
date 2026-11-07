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
}
