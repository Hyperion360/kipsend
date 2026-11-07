<?php // tests/Webhooks/UrlGuardTest.php
namespace App\Tests\Webhooks;
use App\Webhooks\UrlGuard;
use Kip\App;
use PHPUnit\Framework\Attributes\DataProvider;

final class UrlGuardTest extends WebhookTestCase
{
    /** @return array<string,array{string}> */
    public static function blocked(): array
    {
        return [
            'loopback v4' => ['https://127.0.0.1/hook'],
            'loopback v4 with port' => ['https://127.0.0.1:8080/hook'],
            'private 10.x' => ['https://10.1.2.3/hook'],
            'private 172.16' => ['https://172.16.0.1/hook'],
            'private 192.168' => ['https://192.168.1.1/hook'],
            'cloud metadata' => ['https://169.254.169.254/latest/meta-data/'],
            'this network' => ['https://0.0.0.0/hook'],
            'carrier-grade nat' => ['https://100.64.0.1/hook'],
            'multicast' => ['https://224.0.0.1/hook'],
            'loopback v6' => ['https://[::1]/hook'],
            'unspecified v6' => ['https://[::]/hook'],
            'unique local v6' => ['https://[fd00::1]/hook'],
            'link local v6' => ['https://[fe80::1]/hook'],
            'v4 mapped loopback' => ['https://[::ffff:127.0.0.1]/hook'],
            'v4 mapped metadata' => ['https://[::ffff:169.254.169.254]/hook'],
            'a name that resolves privately' => ['https://internal.example.org/hook'],
            'a name that resolves nowhere' => ['https://nowhere.example.org/hook'],
            'plain http' => ['http://hooks.example.org/hook'],
            'ftp' => ['ftp://hooks.example.org/hook'],
            'no scheme' => ['hooks.example.org/hook'],
            'credentials in the url' => ['https://user:pw@hooks.example.org/hook'],
            'decimal ip trick' => ['https://2130706433/hook'],
            'hex ip trick' => ['https://0x7f.1/hook'],
            'bad port' => ['https://hooks.example.org:99999/hook'],
        ];
    }

    #[DataProvider('blocked')]
    public function test_unsafe_urls_are_refused(string $url): void
    {
        $r = $this->guard->check($url);
        $this->assertNotNull($r['error'], $url);
        $this->assertNull($r['ip']);
    }

    public function test_a_public_name_and_a_public_literal_pass_with_the_address_to_pin(): void
    {
        $this->assertSame(['error' => null, 'ip' => '93.184.216.34'], $this->guard->check('https://hooks.example.org/in'));
        $this->assertSame(['error' => null, 'ip' => '8.8.8.8'], $this->guard->check('https://8.8.8.8/in'));
        $this->assertSame(['error' => null, 'ip' => '2606:4700:4700::1111'], $this->guard->check('https://[2606:4700:4700::1111]/in'));
    }

    public function test_one_private_answer_among_public_ones_is_enough_to_refuse(): void
    {
        $this->dns['mixed.example.org'] = ['93.184.216.34', '10.0.0.9'];
        $this->assertNotNull($this->guard->check('https://mixed.example.org/in')['error']);
    }

    public function test_http_is_allowed_only_when_the_config_says_so(): void
    {
        $dev = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app', 'kipsend' => ['webhooks_allow_http' => true]]);
        $guard = new UrlGuard($dev, fn (string $h): array => ['93.184.216.34']);
        $this->assertNull($guard->check('http://hooks.example.org/in')['error']);
        $this->assertNotNull($guard->check('http://127.0.0.1/in')['error'], 'allowing http does not allow private addresses');
    }

    public function test_the_create_form_refuses_unsafe_urls_and_saves_nothing(): void
    {
        foreach (['https://127.0.0.1/x' => 'private or reserved', 'https://internal.example.org/x' => 'private or reserved', 'http://hooks.example.org/x' => 'must start with https'] as $url => $why) {
            $r = $this->admin->postWithToken('/webhooks/create', ['url' => $url, 'events' => ['message.delivered']]);
            $this->assertSame(302, $r->status);
            $this->assertStringContainsString($why, $this->ok($this->admin->get('/webhooks')));
        }
        $this->assertSame(0, $this->rowCount('webhooks'));
    }

    public function test_dns_rebinding_is_caught_at_delivery_time(): void
    {
        $this->admin->postWithToken('/webhooks/create', ['url' => 'https://hooks.example.org/in', 'events' => ['message.delivered']]);
        $this->assertSame(1, $this->rowCount('webhooks'), 'public when saved');
        $this->emitDelivered();

        $this->dns['hooks.example.org'] = ['169.254.169.254']; // the name now points inside
        $this->dispatcher->tick(1_800_000_000);

        $this->assertSame([], $this->sent, 'no request is made');
        $row = $this->deliveries()[0];
        $this->assertSame('failed', $row['state']);
        $this->assertStringStartsWith('Blocked:', $row['error']);

        $this->dns['hooks.example.org'] = ['93.184.216.34']; // and back: the retry goes through
        $this->dispatcher->tick(1_800_000_000 + 60);
        $this->assertCount(1, $this->sent);
        $this->assertSame('93.184.216.34', $this->sent[0]['ip']);
    }

    public function test_the_address_that_passed_is_the_one_the_client_is_given(): void
    {
        $this->hook(['message.delivered'], null, 'https://hooks.example.org/in');
        $this->emitDelivered();
        $this->dns['hooks.example.org'] = ['93.184.216.34', '93.184.216.35'];
        $this->dispatcher->tick(1_800_000_000);
        $this->assertSame('93.184.216.34', $this->sent[0]['ip']);
    }
}
