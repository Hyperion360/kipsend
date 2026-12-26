<?php // tests/Dashboard/UiCopyTest.php
namespace App\Tests\Dashboard;

/** Sentences and names on the admin screens that have to match what the server is really doing. */
final class UiCopyTest extends DashboardTestCase
{
    public function test_the_overview_says_when_mail_is_waiting_instead_of_claiming_there_is_none(): void
    {
        $this->assertStringNotContainsString('No sends are recorded', $this->ok($this->admin->get('/dashboard')));

        $this->seedMessage('pub-wait', 'ann@dest.test', 'queued', gmdate('Y-m-d H:i:s'));
        $body = $this->ok($this->admin->get('/dashboard'));
        $this->assertStringContainsString('No sends are recorded for the last 30 days.', $body);
        $this->assertStringContainsString('href="/messages?status=queued"', $body);
        $this->assertStringNotContainsString('No mail in the last 30 days', $body);
    }

    public function test_buttons_and_headings_share_one_style_of_capitals(): void
    {
        $minor = ['a', 'an', 'and', 'at', 'for', 'of', 'on', 'per', 'the', 'to'];
        $wrong = [];
        foreach (glob(dirname(__DIR__, 2) . '/app/views/{,*/}*.php', GLOB_BRACE) as $view) {
            $markup = preg_replace('/<\?(?:php|=).*?\?>/s', '', (string) file_get_contents($view));
            preg_match_all('#<(button|h1|h2)\b[^>]*>([^<]+)</\1>#', $markup, $found);
            foreach ($found[2] as $text) {
                foreach (preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $i => $word) {
                    if (ctype_lower($word[0]) && ($i === 0 || !in_array($word, $minor, true))) $wrong[] = basename($view) . ": $text";
                }
            }
        }
        $this->assertSame([], array_values(array_unique($wrong)));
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

    public function test_dns_checks_carry_the_names_people_know_them_by(): void
    {
        foreach (['ptr' => 'PTR', 'dkim' => 'DKIM', 'spf' => 'SPF', 'dmarc' => 'DMARC', 'bounce_mx' => 'Bounce MX',
            'spf_bounce' => 'Bounce SPF', 'port25' => 'Port 25', 'mta_sts' => 'MTA-STS'] as $check => $name) {
            $this->assertSame($name, \App\Dashboard\Fmt::label($check));
        }
        $this->assertSame('Hard bounce', \App\Dashboard\Fmt::label('hard_bounce'));
    }

    public function test_a_server_alert_uses_the_same_name_as_the_check(): void
    {
        $this->db->query("INSERT INTO alerts (\"key\", state, since, detail) VALUES ('server:ptr', 'fail', '2026-11-07 01:00:00', 'No reverse DNS')");
        $this->db->query("INSERT INTO alerts (\"key\", state, since, detail) VALUES ('blocklist:zen.spamhaus.org', 'fail', '2026-11-07 01:00:00', 'Listed')");
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('<strong>PTR</strong> since 2026-11-07', $body);
        $this->assertStringNotContainsString('server:ptr', $body);
        $this->assertStringContainsString('<code>blocklist:zen.spamhaus.org</code>', $body, 'other alerts keep their key');
    }

    public function test_the_overview_is_called_what_the_menu_calls_it(): void
    {
        $body = $this->ok($this->admin->get('/dashboard'));
        $this->assertStringContainsString('<h1>Overview</h1>', $body);
        $this->assertStringContainsString('<title>Overview</title>', $body);
    }

    public function test_settings_names_the_buttons_that_change_something(): void
    {
        $body = $this->ok($this->admin->get('/settings'));
        $this->assertStringContainsString('Everything here is read-only except Resume and Run All Checks.', $body);
    }

    public function test_the_import_limit_is_given_in_megabytes(): void
    {
        $this->assertStringContainsString('Up to 2 MB.', $this->ok($this->admin->get('/suppressions')));
    }

    public function test_a_file_the_server_refused_for_its_size_is_called_too_large(): void
    {
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $error) {
            $file = ['name' => 'x.csv', 'type' => '', 'tmp_name' => '', 'error' => $error, 'size' => 0];
            $this->assertSame(302, $this->admin->postWithFile('/suppressions/import', [], 'csv', $file)->status);
            $body = $this->ok($this->admin->get('/suppressions'));
            $this->assertStringContainsString('That file is too large. The limit is 2 MB.', $body);
            $this->assertStringNotContainsString('Choose a CSV file to import.', $body);
        }
    }

    public function test_later_pages_of_sending_addresses_link_back_to_the_first(): void
    {
        $this->db->query("INSERT INTO dmarc_reports (domain_id, org_name, report_id, begin_at, end_at, policy, received_at) VALUES (1,'Receiver','r1','2026-11-05 00:00:00','2026-11-05 23:59:59','none','2026-11-06 00:00:00')");
        $pk = (int) $this->db->lastInsertId();
        for ($i = 1; $i <= 201; $i++) {
            $this->db->query("INSERT INTO dmarc_rows (report_pk, domain_id, source_ip, count, disposition, dkim, spf, header_from) VALUES (?,1,?,1,'none','pass','pass','example.com')", [$pk, sprintf('10.0.%03d.1', $i)]);
        }
        $link = '<a href="/domains/dmarc/1">First page</a>';
        $this->assertStringNotContainsString($link, $this->ok($this->admin->get('/domains/dmarc/1')));
        $this->assertStringContainsString($link, $this->ok($this->admin->get('/domains/dmarc/1', ['after' => '10.0.200.1'])));
        $past = $this->ok($this->admin->get('/domains/dmarc/1', ['after' => '255']));
        $this->assertStringContainsString('No more sources.', $past);
        $this->assertStringContainsString($link, $past);
    }

    public function test_a_webhook_page_has_its_way_back_at_the_top(): void
    {
        $this->db->query("INSERT INTO webhooks (url, secret, events, active, since_event_id, created_at) VALUES ('https://hooks.example.net/x','whsec_x','message.bounced',1,0,'2026-11-01 00:00:00')");
        $body = $this->ok($this->admin->get('/webhooks/show/' . (int) $this->db->lastInsertId()));
        $this->assertMatchesRegularExpression('~<p class="ks-crumb"><a href="/webhooks">Webhooks</a> / <span>Webhook</span></p>\s*<h1>~', $body);
        $this->assertStringNotContainsString('Back to webhooks', $body);
    }
}
