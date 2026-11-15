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

    public function testAcsIsKnownAndIsRelay(): void
    {
        $c = ProviderConfig::fromConfig(['provider' => 'acs', 'acs_endpoint' => 'https://kip.communication.azure.com', 'acs_access_key' => 'a2V5', 'acs_events_secret' => 's3cret']);
        $this->assertSame('acs', $c->name);
        $this->assertTrue($c->isRelay());
        $this->assertSame('https://kip.communication.azure.com', $c->acsEndpoint);
        $this->assertSame('Azure Communication Services', $c->label());
    }

    public function testPostfixAndSesLabelsAndDefaultsAreUnchanged(): void
    {
        $this->assertFalse((new ProviderConfig())->isRelay());
        $this->assertSame('Amazon SES', ProviderConfig::fromConfig(['provider' => 'ses'])->label());
        $this->assertNull((new ProviderConfig())->acsEndpoint);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badEndpoints')]
    public function testAcsRejectsAnEndpointThatIsNotAzureOverHttps(string $endpoint): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProviderConfig::fromConfig(['provider' => 'acs', 'acs_endpoint' => $endpoint]);
    }

    public static function badEndpoints(): array
    {
        return [['http://kip.communication.azure.com'], ['https://evil.example.com'], ['https://kip.communication.azure.com.evil.com'],
            ['https://user@kip.communication.azure.com'], ['https://kip.communication.azure.com:8443'], ['https://kip.communication.azure.com/path']];
    }

    public function testAcsWithNoEndpointYetBootsSoTheSetupPageCanSayWhatIsMissing(): void
    {
        $this->assertSame('acs', ProviderConfig::fromConfig(['provider' => 'acs'])->name);
    }
}
