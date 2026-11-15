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
}
