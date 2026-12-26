<?php // tests/Ops/ApplyRequestTest.php
namespace App\Tests\Ops;
use App\Dns\DkimKeys;
use App\Mail\{BounceDomains, SenderDomains, SuppressMap};
use App\Ops\Throttle;

/**
 * The root helper runs when the app asks it to, by leaving a marker beside the file it rewrote.
 * The name is spelled out here because the path unit and the helper script use it too.
 */
final class ApplyRequestTest extends OpsTestCase
{
    /** Asserts that $write leaves a marker when it changes a file, and none when nothing changed. */
    private function assertAsksOnlyForAChange(string $dir, callable $write): void
    {
        $marker = $dir . '/apply-requested';
        $write();
        $this->assertFileExists($marker, 'a rewritten file asks for an apply run');
        unlink($marker);
        $write();
        $this->assertFileDoesNotExist($marker, 'an unchanged file asks for nothing');
    }

    public function test_a_new_bounce_or_sender_list_asks_for_an_apply_run(): void
    {
        $bounce = new BounceDomains($this->db, $this->spool . '/bounce');
        $this->assertAsksOnlyForAChange($this->spool . '/bounce', fn() => $bounce->write());
        $senders = new SenderDomains($this->db, $this->spool . '/senders', false);
        $this->assertAsksOnlyForAChange($this->spool . '/senders', fn() => $senders->write());
    }

    public function test_a_changed_suppression_list_asks_for_an_apply_run(): void
    {
        $map = new SuppressMap($this->db, $this->spool . '/postfix');
        $this->assertAsksOnlyForAChange($this->spool . '/postfix', fn() => $map->write($this->stamp()));
    }

    public function test_changed_provider_speeds_ask_for_an_apply_run(): void
    {
        $throttle = new Throttle($this->db, $this->alerts, $this->spool . '/postfix', fn() => $this->now);
        $this->assertAsksOnlyForAChange($this->spool . '/postfix', fn() => $throttle->run());
    }

    /** The signer tables are rewritten whether or not they changed; the helper compares them itself. */
    public function test_rewritten_signer_tables_ask_for_an_apply_run(): void
    {
        (new DkimKeys($this->db, $this->spool . '/dkim'))->writeConfig();
        $this->assertFileExists($this->spool . '/dkim/apply-requested');
    }
}
