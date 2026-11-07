<?php // tests/Dns/FakeZone.php
namespace App\Tests\Dns;

use App\Dns\Resolver;

/** An in-memory zone: name => type => records, or a status string such as 'timeout'. */
final class FakeZone
{
    /** @param array<string, array<string, list<string>|string>> $zone */
    public function __construct(public array $zone = []) {}

    public function resolver(): Resolver
    {
        return new Resolver(function (string $name, string $type): array {
            $v = $this->zone[$name][$type] ?? null;
            if (is_string($v)) return ['status' => $v, 'records' => []];
            if ($v === null) return ['status' => isset($this->zone[$name]) ? 'nodata' : 'nxdomain', 'records' => []];
            return ['status' => 'ok', 'records' => $v];
        });
    }
}
