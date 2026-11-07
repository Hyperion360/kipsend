<?php // tests/Dns/ResolverEdgeCasesTest.php
namespace App\Tests\Dns;

use App\Dns\Resolver;
use PHPUnit\Framework\TestCase;

/** Name normalising, CNAME following and its depth cap, and the status helpers. */
final class ResolverEdgeCasesTest extends TestCase
{
    /** @return array{Resolver, \ArrayObject} a resolver over $table (name => type => answer) and the log of lookups */
    private function over(array $table): array
    {
        $log = new \ArrayObject();
        $r = new Resolver(function (string $name, string $type) use ($table, $log): array {
            $log[] = "$name $type";
            return $table[$name][$type] ?? ['status' => 'nxdomain', 'records' => []];
        });
        return [$r, $log];
    }

    private static function ok(string ...$records): array { return ['status' => 'ok', 'records' => $records]; }

    public function test_the_name_is_trimmed_lowercased_and_stripped_of_trailing_dots_and_the_type_is_uppercased(): void
    {
        [$r, $log] = $this->over(['host.test' => ['TXT' => self::ok('x')]]);
        $this->assertSame(['ok', ['x']], [$r->query("  HOST.Test..  ", 'txt')['status'], $r->query('host.test.', 'Txt')['records']]);
        $this->assertSame(['host.test TXT', 'host.test TXT'], $log->getArrayCopy());
    }

    public function test_records_are_reindexed_even_when_the_lookup_returns_gaps(): void
    {
        $r = new Resolver(fn() => ['status' => 'ok', 'records' => [3 => 'a', 7 => 'b']]);
        $this->assertSame(['a', 'b'], $r->query('x.test', 'A')['records']);
    }

    public function test_an_answer_is_not_chased_when_it_has_records_or_the_lookup_failed_or_the_type_is_cname(): void
    {
        [$r, $log] = $this->over(['a.test' => ['A' => self::ok('192.0.2.1')]]);
        $r->query('a.test', 'A');
        $this->assertSame(['a.test A'], $log->getArrayCopy());

        foreach (['timeout', 'error', 'nxdomain'] as $status) {
            [$r, $log] = $this->over(['a.test' => ['A' => ['status' => $status, 'records' => []]]]);
            $this->assertSame($status, $r->query('a.test', 'A')['status']);
            $this->assertSame(['a.test A'], $log->getArrayCopy(), "no CNAME probe after $status");
        }

        [$r, $log] = $this->over([]);
        $r->query('a.test', 'CNAME');
        $this->assertSame(['a.test CNAME'], $log->getArrayCopy());
    }

    public function test_an_empty_answer_with_a_cname_is_followed_and_the_target_answer_is_returned(): void
    {
        foreach (['nodata', 'ok'] as $empty) {
            [$r, $log] = $this->over([
                'a.test' => ['TXT' => ['status' => $empty, 'records' => []], 'CNAME' => self::ok('Real.Test.')],
                'real.test' => ['TXT' => self::ok('v=x')],
            ]);
            $this->assertSame(['status' => 'ok', 'records' => ['v=x']], $r->query('a.test', 'TXT'));
            $this->assertSame(['a.test TXT', 'a.test CNAME', 'real.test TXT'], $log->getArrayCopy());
        }
    }

    public function test_a_cname_to_nowhere_gives_the_targets_status(): void
    {
        [$r] = $this->over(['a.test' => ['TXT' => ['status' => 'nodata', 'records' => []], 'CNAME' => self::ok('gone.test.')], 'gone.test' => ['TXT' => ['status' => 'nodata', 'records' => []]]]);
        $this->assertSame('nodata', $r->query('a.test', 'TXT')['status']);
    }

    public function test_a_cname_loop_stops_at_the_depth_cap_instead_of_running_forever(): void
    {
        [$r, $log] = $this->over([
            'a.test' => ['TXT' => ['status' => 'nodata', 'records' => []], 'CNAME' => self::ok('b.test.')],
            'b.test' => ['TXT' => ['status' => 'nodata', 'records' => []], 'CNAME' => self::ok('a.test.')],
        ]);
        $out = $r->query('a.test', 'TXT');
        $this->assertSame([], $out['records']);
        // One TXT lookup per hop for depths 0..8, plus one CNAME probe for each of the first eight.
        $this->assertCount(9 + 8, $log);
    }

    public function test_status_helpers(): void
    {
        $this->assertSame([false, false, false, true, true], array_map([Resolver::class, 'failed'], ['ok', 'nxdomain', 'nodata', 'timeout', 'error']));
        $this->assertSame([false, true, true, false, false], array_map([Resolver::class, 'isAbsent'], ['ok', 'nxdomain', 'nodata', 'timeout', 'error']));
        $this->assertFalse(Resolver::failed('anything-else'));
        $this->assertFalse(Resolver::isAbsent(''));
    }

    public function test_the_system_lookup_rejects_a_record_type_it_does_not_know_without_asking_the_network(): void
    {
        $out = (new Resolver())->query('example.test', 'SRV');
        $this->assertSame(['status' => 'error', 'records' => []], $out);
    }
}
