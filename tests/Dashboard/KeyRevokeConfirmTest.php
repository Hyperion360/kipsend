<?php // tests/Dashboard/KeyRevokeConfirmTest.php
namespace App\Tests\Dashboard;

/** Revoking a key cannot be undone, so it takes a second click, with no JavaScript. */
final class KeyRevokeConfirmTest extends DashboardTestCase
{
    public function test_revoking_takes_a_second_click_that_says_what_stops(): void
    {
        $this->admin->postWithToken('/keys/create', ['name' => 'Website', 'daily_limit' => '50']);
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8">' . $this->ok($this->admin->get('/keys')));
        $x = new \DOMXPath($doc);
        $details = $x->query("//form[@action='/keys/revoke/1']/ancestor::details")->item(0);
        $this->assertNotNull($details, 'the revoke button is one click from the page');
        $text = fn(string $path) => trim((string) $x->query($path, $details)->item(0)?->textContent);

        $this->assertFalse($details->hasAttribute('open'));
        // The key's name is part of both controls for screen readers, so two rows never sound alike.
        $this->assertSame('Revoke Website', $text('summary'));
        $this->assertSame('The app using this key stops sending at once. This cannot be undone.', $text('p'));
        $this->assertSame('Yes, Revoke Website', $text('form/button'));
    }
}
