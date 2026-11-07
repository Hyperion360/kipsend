<?php // app/src/Dns/CheckResult.php
namespace App\Dns;

/**
 * One verdict. status is pass, warn, fail or unknown; unknown means the
 * lookup itself failed (timeout, broken resolver), so nothing can be said
 * about the record. `expected` is the exact value to publish, when there is one.
 */
final class CheckResult
{
    public const PASS = 'pass';
    public const WARN = 'warn';
    public const FAIL = 'fail';
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $name,
        public readonly string $status,
        public readonly string $message,
        public readonly ?string $expected = null,
    ) {}
}
