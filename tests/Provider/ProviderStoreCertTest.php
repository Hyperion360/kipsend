<?php // tests/Provider/ProviderStoreCertTest.php
namespace App\Tests\Provider;
use App\Provider\ProviderStore;
use App\Tests\Ops\OpsTestCase;

final class ProviderStoreCertTest extends OpsTestCase
{
    private const URL = 'https://sns.us-east-1.amazonaws.com/x.pem';
    private const PEM = "-----BEGIN CERTIFICATE-----\nabc\n-----END CERTIFICATE-----\n";

    public function test_a_cert_is_fetched_once_then_served_from_the_table(): void
    {
        $calls = 0;
        $s = new ProviderStore($this->db, function (string $u) use (&$calls) { $calls++; return self::PEM; });
        $this->assertSame(self::PEM, $s->cert(self::URL));
        $this->assertSame(self::PEM, $s->cert(self::URL));
        $this->assertSame(1, $calls);
    }

    public function test_a_body_that_is_not_a_certificate_is_refused_and_not_stored(): void
    {
        $calls = 0;
        $s = new ProviderStore($this->db, function () use (&$calls) { $calls++; return '<html>nope</html>'; });
        $this->assertNull($s->cert(self::URL));
        $this->assertNull($this->db->one('SELECT pem FROM provider_certs WHERE url = ?', [self::URL]));
    }

    public function test_an_oversized_body_is_refused(): void
    {
        $s = new ProviderStore($this->db, fn() => self::PEM . str_repeat('A', 20000));
        $this->assertNull($s->cert(self::URL));
        $this->assertNull($this->db->one('SELECT pem FROM provider_certs WHERE url = ?', [self::URL]));
    }

    public function test_a_failed_fetch_returns_null(): void
    {
        $this->assertNull((new ProviderStore($this->db, fn() => null))->cert(self::URL));
    }
}
