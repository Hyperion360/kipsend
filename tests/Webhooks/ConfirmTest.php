<?php // tests/Webhooks/ConfirmTest.php
namespace App\Tests\Webhooks;

/** Deleting a webhook and replacing its secret both take a second click, with no JavaScript. */
final class ConfirmTest extends WebhookTestCase
{
    /** @return array{summary: string, warning: string, button: string, open: bool}|null */
    private function disclosureAround(string $action): ?array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8">' . $this->ok($this->admin->get('/webhooks/show/1')));
        $x = new \DOMXPath($doc);
        $details = $x->query("//form[@action='$action']/ancestor::details")->item(0);
        if ($details === null) return null;
        $text = fn(string $path) => trim((string) $x->query($path, $details)->item(0)?->textContent);
        return ['summary' => $text('summary'), 'warning' => $text('p'), 'button' => $text('form/button'), 'open' => $details->hasAttribute('open')];
    }

    public function test_deleting_takes_a_second_click_that_says_what_is_lost(): void
    {
        $this->hook();
        $shown = $this->disclosureAround('/webhooks/delete/1');
        $this->assertNotNull($shown, 'the delete button is one click from the page');
        $this->assertFalse($shown['open']);
        $this->assertSame('Delete Webhook', $shown['summary']);
        $this->assertSame('Nothing more is sent to this address, and its delivery history is removed. This cannot be undone.', $shown['warning']);
        $this->assertSame('Yes, Delete Webhook', $shown['button']);
    }

    public function test_a_new_secret_takes_a_second_click_that_says_what_breaks(): void
    {
        $this->hook();
        $shown = $this->disclosureAround('/webhooks/rotate/1');
        $this->assertNotNull($shown, 'the new secret button is one click from the page');
        $this->assertFalse($shown['open']);
        $this->assertSame('Make New Secret', $shown['summary']);
        $this->assertSame('Kipsend signs with the new secret at once, and your app rejects requests until you give it that secret.', $shown['warning']);
        $this->assertSame('Yes, Make New Secret', $shown['button']);
    }
}
