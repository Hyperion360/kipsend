<?php // tests/Dashboard/UiCopyTest.php
namespace App\Tests\Dashboard;

/** Sentences and names on the admin screens that have to match what the server is really doing. */
final class UiCopyTest extends DashboardTestCase
{
    public function test_the_overview_says_when_mail_is_waiting_instead_of_claiming_there_is_none(): void
    {
        $this->assertStringNotContainsString('Nothing has left this server', $this->ok($this->admin->get('/dashboard')));

        $this->seedMessage('pub-wait', 'ann@dest.test', 'queued', gmdate('Y-m-d H:i:s'));
        $body = $this->ok($this->admin->get('/dashboard'));
        $this->assertStringContainsString('Nothing has left this server in the last 30 days.', $body);
        $this->assertStringContainsString('href="/messages?status=queued"', $body);
        $this->assertStringNotContainsString('No mail in the last 30 days', $body);
    }

    public function test_every_page_names_the_product_in_its_header(): void
    {
        foreach ([$this->admin->get('/dashboard'), $this->guest->get('/')] as $r) {
            $this->assertStringContainsString('<a href="/" class="ks-brand">Kipsend</a>', $this->ok($r));
        }
    }

    public function test_a_domain_without_a_key_says_where_its_dkim_record_will_come_from(): void
    {
        $body = $this->ok($this->admin->get('/domains/show/1'));
        $this->assertStringContainsString('This domain has no DKIM key yet.', $body);
        $this->assertStringContainsString('<a href="#dk-h">Generate a key</a>', $body);

        $this->admin->postWithToken('/domains/generatekey/1');
        $this->assertStringNotContainsString('This domain has no DKIM key yet.', $this->ok($this->admin->get('/domains/show/1')));
    }
}
