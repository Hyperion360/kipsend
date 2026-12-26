<?php // app/src/Support/Cidr.php
namespace App\Support;

/** Whether an address falls under a network prefix, IPv4 or IPv6. */
final class Cidr
{
    /**
     * True when the first $bits bits of the two addresses agree. Nothing is checked here: both
     * must be inet_pton() output of the same family, and $bits no longer than the address.
     */
    public static function contains(string $network, string $address, int $bits): bool
    {
        $whole = intdiv($bits, 8);
        if (substr($address, 0, $whole) !== substr($network, 0, $whole)) return false;
        $rest = $bits % 8;
        if ($rest === 0) return true;
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($address[$whole]) & $mask) === (ord($network[$whole]) & $mask);
    }
}
