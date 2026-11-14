<?php
namespace App\Tests\Provider;
use App\Provider\ProviderConfig;
use PHPUnit\Framework\TestCase;

final class ProviderConfigTest extends TestCase
{
    public function test_default_is_postfix_only_and_not_a_relay(): void
    {
        $c = ProviderConfig::fromConfig([]);
        $this->assertSame('postfix', $c->name);
        $this->assertFalse($c->isRelay());
        $this->assertNull($c->topicArn);
    }

    public function test_ses_is_a_relay_and_carries_its_settings(): void
    {
        $c = ProviderConfig::fromConfig(['provider' => 'ses', 'ses_topic_arn' => 'arn:aws:sns:us-east-1:1:t', 'ses_region' => 'us-east-1', 'ses_config_set' => 'ks']);
        $this->assertTrue($c->isRelay());
        $this->assertSame('arn:aws:sns:us-east-1:1:t', $c->topicArn);
        $this->assertSame('ks', $c->configurationSet);
    }

    public function test_a_typo_fails_loudly_instead_of_silently_sending_direct(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProviderConfig::fromConfig(['provider' => 'sess']);
    }
}
