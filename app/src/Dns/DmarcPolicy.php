<?php // app/src/Dns/DmarcPolicy.php
namespace App\Dns;

/** Reading and writing DMARC TXT records (RFC 7489). Pure. */
final class DmarcPolicy
{
    /** @return array<string,string> tag => value, first occurrence wins */
    public static function tags(string $txt): array
    {
        $out = [];
        foreach (explode(';', $txt) as $part) {
            if (!str_contains($part, '=')) continue;
            [$k, $v] = explode('=', $part, 2);
            $k = strtolower(trim($k));
            if (!isset($out[$k])) $out[$k] = trim($v);
        }
        return $out;
    }

    public static function isPolicy(string $value): bool
    {
        return in_array(strtolower($value), ['none', 'quarantine', 'reject'], true);
    }

    /** True when a rua value holds at least one address written as a URI. */
    public static function hasReportUri(string $rua): bool
    {
        foreach (explode(',', $rua) as $uri) {
            if (preg_match('/^[a-z][a-z0-9+.-]*:\S+$/i', trim($uri))) return true;
        }
        return false;
    }

    /** Where aggregate reports should go. A relay provider delivers nothing to the bounce domain, so it cannot take them. */
    public static function reportAddress(string $name, string $bounce, bool $relay): string
    {
        return $relay ? "postmaster@$name" : "dmarc@$bounce";
    }

    public static function suggest(string $rua): string
    {
        return "v=DMARC1; p=none; rua=mailto:$rua";
    }

    /** @return list<string> parents of a name, nearest first, never a single label, at most four */
    public static function parents(string $name): array
    {
        $labels = explode('.', $name);
        $out = [];
        while (count($labels) > 2 && count($out) < 4) {
            array_shift($labels);
            $out[] = implode('.', $labels);
        }
        return $out;
    }
}
