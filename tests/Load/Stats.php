<?php // tests/Load/Stats.php
namespace App\Tests\Load;

/** Percentiles and small text formatting helpers. */
final class Stats
{
    /** @param list<float> $xs @return float the p-th percentile (0 to 100), nearest rank */
    public static function pct(array $xs, float $p): float
    {
        if ($xs === []) return 0.0;
        sort($xs);
        return $xs[max(0, (int) ceil($p / 100 * count($xs)) - 1)];
    }

    /** @param list<float> $xs seconds @return array{n:int,p50:float,p95:float,p99:float,max:float} milliseconds */
    public static function latency(array $xs): array
    {
        return ['n' => count($xs), 'p50' => self::pct($xs, 50) * 1000, 'p95' => self::pct($xs, 95) * 1000, 'p99' => self::pct($xs, 99) * 1000, 'max' => ($xs === [] ? 0 : max($xs)) * 1000];
    }

    /** @param list<list<string|int|float>> $rows */
    public static function table(array $head, array $rows): string
    {
        $w = array_map('strlen', $head);
        $cells = array_map(fn ($r) => array_map(fn ($c) => is_float($c) ? number_format($c, $c < 10 ? 2 : 1) : (string) $c, $r), $rows);
        foreach ($cells as $r) foreach ($r as $i => $c) $w[$i] = max($w[$i], strlen($c));
        $line = fn (array $r) => rtrim(implode('  ', array_map(fn ($c, $i) => str_pad($c, $w[$i]), $r, array_keys($r))));
        return $line($head) . "\n" . implode("\n", array_map($line, $cells)) . "\n";
    }
}
