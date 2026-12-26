<?php // tests/Support/CidrTest.php
use App\Support\Cidr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CidrTest extends TestCase
{
    #[DataProvider('ranges')]
    public function test_a_range_holds_exactly_the_addresses_sharing_its_prefix(string $network, int $bits, string $address, bool $inside): void
    {
        $this->assertSame($inside, Cidr::contains(inet_pton($network), inet_pton($address), $bits));
    }

    /** @return iterable<string,array{string,int,string,bool}> */
    public static function ranges(): iterable
    {
        yield 'first address of a /24' => ['192.0.2.0', 24, '192.0.2.0', true];
        yield 'last address of a /24' => ['192.0.2.0', 24, '192.0.2.255', true];
        yield 'one past a /24' => ['192.0.2.0', 24, '192.0.3.0', false];
        yield 'last address of a /20' => ['10.1.16.0', 20, '10.1.31.255', true];
        yield 'one past a /20' => ['10.1.16.0', 20, '10.1.32.0', false];
        yield 'one before a /20' => ['10.1.16.0', 20, '10.1.15.255', false];
        yield 'host bits of the network are ignored' => ['10.1.17.9', 20, '10.1.16.1', true];
        yield 'a /32 is one address' => ['192.0.2.7', 32, '192.0.2.7', true];
        yield 'the neighbour of a /32' => ['192.0.2.7', 32, '192.0.2.6', false];
        yield 'a /0 holds everything' => ['0.0.0.0', 0, '203.0.113.9', true];
        yield 'inside an IPv6 /33' => ['2001:db8::', 33, '2001:db8:7fff::1', true];
        yield 'outside an IPv6 /33' => ['2001:db8::', 33, '2001:db8:8000::1', false];
        yield 'an IPv6 /128' => ['2001:db8::1', 128, '2001:db8::2', false];
    }
}
