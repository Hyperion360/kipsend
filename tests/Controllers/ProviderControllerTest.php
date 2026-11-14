<?php // tests/Controllers/ProviderControllerTest.php
namespace App\Tests\Controllers;
use App\Provider\{ProviderConfig, ProviderStore};
use App\Tests\Dashboard\DashboardTestCase;

final class ProviderControllerTest extends DashboardTestCase
{
    private function relay(?string $topic = 'arn:aws:sns:us-west-2:1:t'): void
    {
        $this->app->container->instance(ProviderConfig::class, new ProviderConfig('ses', $topic, 'us-east-1', 'kipsend'));
    }

    public function test_a_guest_is_sent_to_login_and_a_member_gets_403(): void
    {
        $this->assertSame(302, $this->guest->get('/provider')->status);
        $this->assertSame(403, $this->member->get('/provider')->status);
    }

    public function test_postfix_mode_says_there_is_nothing_to_set_up(): void
    {
        $body = $this->ok($this->admin->get('/provider'));
        $this->assertStringContainsString('Postfix-only mode. Nothing to set up.', $body);
        $this->assertStringNotContainsString('Fix this', $body);
        $this->assertStringContainsString('href="/provider"', $body);
    }

    public function test_ses_mode_lists_checks_and_escapes_the_last_error(): void
    {
        $this->relay();
        (new ProviderStore($this->db))->record('last_error', '<script>alert(1)</script>');
        $this->seedMessage('old', 'a@dest.test', 'accepted', gmdate('Y-m-d H:i:s', time() - 7200));
        $body = $this->ok($this->admin->get('/provider'));
        $this->assertStringContainsString('Fix this', $body);
        $this->assertStringContainsString('The topic is in us-west-2 but you said us-east-1.', $body);
        $this->assertStringContainsString('1 message was accepted by SES over an hour ago', $body);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
    }

    public function test_ses_with_no_topic_shows_a_fix(): void
    {
        $this->relay(null);
        $this->assertStringContainsString('KIPSEND_SES_TOPIC_ARN', $this->ok($this->admin->get('/provider')));
    }
}
