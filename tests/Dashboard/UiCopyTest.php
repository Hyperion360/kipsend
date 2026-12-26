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

    public function test_a_page_past_the_last_suppression_does_not_say_the_list_is_empty(): void
    {
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('s@x.test','manual','t','2026-01-01 00:00:00')");
        $body = $this->ok($this->admin->get('/suppressions', ['page' => '9']));
        $this->assertStringContainsString('No more suppressions. <a href="/suppressions">Back to the first page</a>', $body);
        $this->assertStringNotContainsString('No suppressions yet', $body);

        $body = $this->ok($this->admin->get('/suppressions', ['q' => 's', 'page' => '9']));
        $this->assertStringContainsString('No more suppressions. <a href="/suppressions?q=s">Back to the first page</a>', $body);
        $this->assertStringNotContainsString('No suppressed address starts with that', $body);
    }

    public function test_a_suppressed_message_does_not_promise_delivery_events(): void
    {
        $this->seedMessage('pub-supp', 'ann@dest.test', 'suppressed');
        $body = $this->ok($this->admin->get('/messages/show/pub-supp'));
        $this->assertStringContainsString('This message was not sent, because the address is on the suppression list.', $body);
        $this->assertStringNotContainsString('No delivery events yet', $body);
    }
}
