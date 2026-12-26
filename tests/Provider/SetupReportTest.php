<?php // tests/Provider/SetupReportTest.php
namespace App\Tests\Provider;
use App\Provider\{ProviderConfig, SetupReport};
use PHPUnit\Framework\TestCase;

final class SetupReportTest extends TestCase
{
    private const TOPIC = 'arn:aws:sns:us-east-1:123456789012:kipsend-events';
    private const NOW = 1794000000; // 2026-11-06 fixed clock

    private function ses(?string $topic = self::TOPIC, ?string $region = 'us-east-1'): ProviderConfig
    {
        return new ProviderConfig('ses', $topic, $region, 'kipsend');
    }

    private function row(string $v, int $ago = 0): array
    {
        return ['value' => $v, 'updated_at' => gmdate('Y-m-d H:i:s', self::NOW - $ago)];
    }

    /** @return array<string,array{ok:bool,title:string,fix:string}> keyed by title */
    private function byTitle(array $checks): array
    {
        $out = [];
        foreach ($checks as $c) $out[$c['title']] = $c;
        return $out;
    }

    public function test_postfix_mode_has_nothing_to_check(): void
    {
        $this->assertSame([], SetupReport::build(new ProviderConfig(), [], 0, self::NOW));
    }

    public function test_a_healthy_setup_is_all_ok(): void
    {
        $status = ['subscription' => $this->row('confirmed', 900), 'last_event_at' => $this->row(gmdate('Y-m-d H:i:s', self::NOW - 300), 300)];
        $checks = SetupReport::build($this->ses(), $status, 0, self::NOW);
        $this->assertNotEmpty($checks);
        foreach ($checks as $c) $this->assertTrue($c['ok'], $c['title'] . ': ' . $c['fix']);
        $this->assertStringContainsString('5 minutes ago', $this->byTitle($checks)['Events Are Arriving']['fix']);
    }

    public function test_ses_with_no_topic_arn_is_a_fix_this(): void
    {
        $t = $this->byTitle(SetupReport::build($this->ses(null), [], 0, self::NOW));
        $this->assertFalse($t['SNS Topic Is Set']['ok']);
        $this->assertStringContainsString('KIPSEND_SES_TOPIC_ARN', $t['SNS Topic Is Set']['fix']);
    }

    public function test_a_region_mismatch_names_both_regions(): void
    {
        $t = $this->byTitle(SetupReport::build($this->ses('arn:aws:sns:us-west-2:123456789012:kipsend-events', 'us-east-1'), [], 0, self::NOW));
        $this->assertFalse($t['Topic Region Matches SES Region']['ok']);
        $this->assertStringContainsString('The topic is in us-west-2 but you said us-east-1. SES and SNS must be in the same region.', $t['Topic Region Matches SES Region']['fix']);
    }

    public function test_a_missing_ses_region_is_a_fix_this(): void
    {
        $t = $this->byTitle(SetupReport::build($this->ses(self::TOPIC, null), [], 0, self::NOW));
        $this->assertFalse($t['Topic Region Matches SES Region']['ok']);
        $this->assertStringContainsString('KIPSEND_SES_REGION', $t['Topic Region Matches SES Region']['fix']);
    }

    public function test_no_subscription_explains_how_to_subscribe(): void
    {
        $t = $this->byTitle(SetupReport::build($this->ses(), [], 0, self::NOW));
        $this->assertFalse($t['Amazon Has Confirmed the Subscription']['ok']);
        $this->assertStringContainsString('/events/ses', $t['Amazon Has Confirmed the Subscription']['fix']);
        $this->assertStringContainsString('Cloudflare', $t['Amazon Has Confirmed the Subscription']['fix']);
    }

    public function test_a_failed_confirmation_is_not_ok(): void
    {
        $t = $this->byTitle(SetupReport::build($this->ses(), ['subscription' => $this->row('confirm_failed')], 0, self::NOW));
        $this->assertFalse($t['Amazon Has Confirmed the Subscription']['ok']);
        $this->assertStringContainsString('could not confirm', $t['Amazon Has Confirmed the Subscription']['fix']);
    }

    public function test_confirmed_but_no_events_names_the_configuration_set(): void
    {
        $t = $this->byTitle(SetupReport::build(new ProviderConfig('ses', self::TOPIC, 'us-east-1', 'my-set'), ['subscription' => $this->row('confirmed')], 0, self::NOW));
        $this->assertTrue($t['Amazon Has Confirmed the Subscription']['ok']);
        $this->assertFalse($t['Events Are Arriving']['ok']);
        $this->assertStringContainsString('Subscribed but no events yet.', $t['Events Are Arriving']['fix']);
        $this->assertStringContainsString('my-set', $t['Events Are Arriving']['fix']);
    }

    public function test_the_last_error_is_shown_verbatim_with_its_time(): void
    {
        $t = $this->byTitle(SetupReport::build($this->ses(), ['last_error' => $this->row('Bad <b>signature</b>', 60)], 0, self::NOW));
        $this->assertFalse($t['Last Error from Amazon']['ok']);
        $this->assertStringContainsString('Bad <b>signature</b>', $t['Last Error from Amazon']['fix']);
        $this->assertStringContainsString(gmdate('Y-m-d H:i:s', self::NOW - 60), $t['Last Error from Amazon']['fix']);
    }

    public function test_an_error_older_than_the_last_good_event_is_shown_as_resolved(): void
    {
        $status = ['last_error' => $this->row('Bad signature', 600), 'last_event_at' => $this->row(gmdate('Y-m-d H:i:s', self::NOW - 60), 60)];
        $t = $this->byTitle(SetupReport::build($this->ses(), $status, 0, self::NOW));
        $this->assertTrue($t['Last Error from Amazon']['ok']);
        $this->assertStringContainsString('Earlier error, since resolved', $t['Last Error from Amazon']['fix']);
        $this->assertStringContainsString('Bad signature', $t['Last Error from Amazon']['fix']);
    }

    public function test_an_error_newer_than_the_last_event_stays_a_problem(): void
    {
        $status = ['last_error' => $this->row('Wrong topic', 30), 'last_event_at' => $this->row(gmdate('Y-m-d H:i:s', self::NOW - 600), 600)];
        $this->assertFalse($this->byTitle(SetupReport::build($this->ses(), $status, 0, self::NOW))['Last Error from Amazon']['ok']);
    }

    public function test_the_subscribe_hint_has_no_backticks_or_placeholders(): void
    {
        $plain = $this->byTitle(SetupReport::build($this->ses(), [], 0, self::NOW))['Amazon Has Confirmed the Subscription']['fix'];
        $withHost = $this->byTitle(SetupReport::build($this->ses(), [], 0, self::NOW, 'mail.example.com'))['Amazon Has Confirmed the Subscription']['fix'];
        $this->assertStringContainsString('https://mail.example.com/events/ses', $withHost);
        foreach ([$plain, $withHost] as $f) { $this->assertStringNotContainsString('`', $f); $this->assertStringNotContainsString('<your', $f); }
        $bad = $this->byTitle(SetupReport::build($this->ses(), [], 0, self::NOW, 'x"><script>'))['Amazon Has Confirmed the Subscription']['fix'];
        $this->assertStringNotContainsString('<script>', $bad);
    }

    public function test_a_malformed_topic_arn_is_said_plainly(): void
    {
        $t = $this->byTitle(SetupReport::build($this->ses('not-an-arn'), [], 0, self::NOW));
        $this->assertStringContainsString('does not look like an Amazon ARN', $t['Topic Region Matches SES Region']['fix']);
        $this->assertStringNotContainsString('is in  but', $t['Topic Region Matches SES Region']['fix']);
    }

    public function test_stuck_accepted_messages_are_counted(): void
    {
        $t = $this->byTitle(SetupReport::build($this->ses(), [], 3, self::NOW));
        $this->assertFalse($t['No Messages Are Stuck']['ok']);
        $this->assertStringContainsString('3 messages were accepted by SES over an hour ago and have no outcome. Events are probably not arriving.', $t['No Messages Are Stuck']['fix']);
        $one = $this->byTitle(SetupReport::build($this->ses(), [], 1, self::NOW));
        $this->assertStringContainsString('1 message was accepted', $one['No Messages Are Stuck']['fix']);
    }

    public function test_titles_are_chicago_headline_case(): void
    {
        foreach (SetupReport::build($this->ses(), ['last_error' => $this->row('x')], 2, self::NOW) as $c) {
            foreach (explode(' ', $c['title']) as $i => $w) {
                if ($i > 0 && in_array($w, ['the', 'from', 'a', 'of', 'to', 'in', 'by'], true)) continue;
                $this->assertMatchesRegularExpression('/^[A-Z]/', $w, $c['title']);
            }
        }
    }

    // ---- acs ----

    private const ACS_KEY = 'DISTINCTIVE-ACCESS-KEY-000111222333444';
    private const ACS_SECRET = 'DISTINCTIVE-EVENTS-SECRET-998877665544';

    private function acs(?string $endpoint = 'https://kip.communication.azure.com', ?string $key = self::ACS_KEY, ?string $secret = self::ACS_SECRET): ProviderConfig
    {
        return new ProviderConfig('acs', null, null, 'kipsend', $endpoint, $key, $secret);
    }

    public function test_an_healthy_acs_setup_lists_every_check(): void
    {
        $status = ['last_event_at' => $this->row(gmdate('Y-m-d H:i:s', self::NOW - 120), 120)];
        $checks = SetupReport::build($this->acs(), $status, 0, self::NOW, 'mail.example.com');
        $titles = array_column($checks, 'title');
        foreach (['Azure Communication Services Sends Your Mail', 'Endpoint Is Set', 'Access Key Is Set', 'Events Secret Is Set',
            'Event Grid Is Sending Reports', 'Events Are Arriving', 'No Messages Are Stuck'] as $want) {
            $this->assertContains($want, $titles, $want);
        }
        foreach ($checks as $c) $this->assertTrue($c['ok'], $c['title'] . ': ' . $c['fix']);
    }

    public function test_acs_before_the_first_event_explains_the_subscription(): void
    {
        $t = $this->byTitle(SetupReport::build($this->acs(), [], 0, self::NOW, 'mail.example.com'));
        $this->assertFalse($t['Event Grid Is Sending Reports']['ok']);
        $fix = $t['Event Grid Is Sending Reports']['fix'];
        $this->assertStringContainsString('https://mail.example.com/events/acs', $fix);
        $this->assertStringContainsString('X-Kipsend-Events-Key', $fix);
        $this->assertStringContainsString('EmailDeliveryReportReceived', $fix);
        $this->assertFalse($t['Events Are Arriving']['ok']);
        $this->assertArrayNotHasKey('Last Error from Azure', $t);
        $this->assertTrue($t['No Messages Are Stuck']['ok']);
    }

    public function test_without_a_usable_host_both_hints_describe_the_events_address(): void
    {
        foreach ([null, 'x"><script>'] as $host) {
            $ses = $this->byTitle(SetupReport::build($this->ses(), [], 0, self::NOW, $host))['Amazon Has Confirmed the Subscription']['fix'];
            $this->assertStringContainsString('In SNS, subscribe the address of this site followed by /events/ses, starting with https:// over HTTPS.', $ses);
            $acs = $this->byTitle(SetupReport::build($this->acs(), [], 0, self::NOW, $host))['Event Grid Is Sending Reports']['fix'];
            $this->assertStringContainsString('pointed at the address of this site followed by /events/acs, starting with https://, and add', $acs);
        }
        $port = $this->byTitle(SetupReport::build($this->ses(), [], 0, self::NOW, 'mail.example.com:8443'))['Amazon Has Confirmed the Subscription']['fix'];
        $this->assertStringContainsString('subscribe https://mail.example.com:8443/events/ses over HTTPS.', $port);
    }

    public function test_acs_with_missing_settings_names_the_env_vars(): void
    {
        $t = $this->byTitle(SetupReport::build($this->acs(null, '', 'short'), [], 0, self::NOW));
        $this->assertFalse($t['Endpoint Is Set']['ok']);
        $this->assertStringContainsString('KIPSEND_ACS_ENDPOINT', $t['Endpoint Is Set']['fix']);
        $this->assertFalse($t['Access Key Is Set']['ok']);
        $this->assertStringContainsString('KIPSEND_ACS_ACCESS_KEY', $t['Access Key Is Set']['fix']);
        $this->assertFalse($t['Events Secret Is Set']['ok']);
        $this->assertStringContainsString('KIPSEND_ACS_EVENTS_SECRET', $t['Events Secret Is Set']['fix']);
    }

    public function test_acs_rows_never_print_the_key_or_the_secret(): void
    {
        $status = ['last_error' => $this->row('The key was refused', 60), 'last_event_at' => $this->row(gmdate('Y-m-d H:i:s', self::NOW - 10), 10)];
        $checks = SetupReport::build($this->acs(), $status, 2, self::NOW, 'mail.example.com');
        $this->assertNotEmpty($checks);
        foreach ($checks as $c) {
            $this->assertStringNotContainsString(self::ACS_KEY, $c['title'] . ' ' . $c['fix']);
            $this->assertStringNotContainsString(self::ACS_SECRET, $c['title'] . ' ' . $c['fix']);
        }
        $this->assertFalse($this->byTitle($checks)['No Messages Are Stuck']['ok']);
        $this->assertStringContainsString('accepted by Azure', $this->byTitle($checks)['No Messages Are Stuck']['fix']);
    }

    public function test_acs_last_error_is_titled_for_azure(): void
    {
        $t = $this->byTitle(SetupReport::build($this->acs(), ['last_error' => $this->row('Wrong topic', 60)], 0, self::NOW));
        $this->assertFalse($t['Last Error from Azure']['ok']);
        $this->assertStringContainsString('Wrong topic', $t['Last Error from Azure']['fix']);
    }
}
