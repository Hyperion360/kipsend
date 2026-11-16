<?php // tests/Mail/TransportSeamTest.php
namespace App\Tests\Mail;
use PHPUnit\Framework\TestCase;

final class TransportSeamTest extends TestCase
{
    public function testSendmailIsATransportAndStillReturnsNull(): void
    {
        $this->assertInstanceOf(\App\Mail\Transport::class, new \App\Mail\Sendmail('/usr/bin/true'));
        if (!is_executable('/usr/bin/true')) {
            $this->markTestSkipped('/usr/bin/true is not available.');
        }
        $this->assertNull((new \App\Mail\Sendmail('/usr/bin/true'))->deliver('a@b.test', ['c@d.test'], "Subject: x\r\n\r\nbody"));
    }

    /** The factory picks the transport from the provider: acs gets AcsTransport plus the link processor, everyone else keeps sendmail with none. */
    public function testFactoryWiringFollowsTheProvider(): void
    {
        $app = new \Kip\App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($app->container->make(\Kip\Database::class));
        $c = $app->container;
        $c->instance(\App\Mail\Sendmail::class, new \App\Mail\Sendmail('/usr/bin/true'));

        $acs = ['provider' => 'acs', 'acs_endpoint' => 'https://kip.communication.azure.com', 'acs_access_key' => 'a2V5', 'acs_events_secret' => 'topsecret'];
        $c->instance(\App\Provider\ProviderConfig::class, \App\Provider\ProviderConfig::fromConfig($acs));
        $service = \App\Mail\SendServiceFactory::make($c, []);
        $this->assertInstanceOf(\App\Provider\Acs\AcsTransport::class, $this->propertyOf($service, 'transport'));
        $this->assertInstanceOf(\App\Mail\Bounce\LogProcessor::class, $this->propertyOf($service, 'processor'));

        $c->instance(\App\Provider\ProviderConfig::class, new \App\Provider\ProviderConfig());
        $service = \App\Mail\SendServiceFactory::make($c, []);
        $this->assertInstanceOf(\App\Mail\Sendmail::class, $this->propertyOf($service, 'transport'));
        $this->assertNull($this->propertyOf($service, 'processor'));
    }

    /** Wiring is the behavior under test; the service exposes no getter, so the private seam is read directly. */
    private function propertyOf(object $o, string $name): mixed
    {
        $p = new \ReflectionProperty($o, $name);
        return $p->getValue($o);
    }
}
