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

    /** Postfix's sendmail can refuse before reading the message. Its own error is the report, not the broken pipe. */
    public function testASendmailThatRefusesWithoutReadingReportsItsOwnErrorAndNothingElse(): void
    {
        $bin = tempnam(sys_get_temp_dir(), 'ks-sendmail-');
        file_put_contents($bin, "#!/bin/sh\nexec 0<&-\necho 'not allowed' >&2\nexit 77\n");
        chmod($bin, 0700);
        $notices = [];
        $was = error_reporting(E_ALL); // so that only a notice the code itself silences goes unrecorded
        set_error_handler(function (int $level, string $message) use (&$notices): bool {
            if (error_reporting() & $level) $notices[] = $message;
            return true;
        });
        try {
            (new \App\Mail\Sendmail($bin))->deliver('a@b.test', ['c@d.test'], str_repeat('x', 200000));
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('sendmail exited 77: not allowed', $e->getMessage());
        } finally {
            restore_error_handler();
            error_reporting($was);
            unlink($bin);
        }
        $this->assertSame([], $notices);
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
