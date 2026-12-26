<?php // tests/Provider/Ses/BinTest.php
namespace App\Tests\Provider\Ses;

use PHPUnit\Framework\TestCase;

/**
 * bin/kipsend ses:* run as a process with no AWS credentials in its environment,
 * so every case here stops before anything could be sent.
 */
final class BinTest extends TestCase
{
    private const ARN = 'arn:aws:sns:us-east-1:123456789012:kipsend-events';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-ses-bin-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) unlink($f);
        rmdir($this->dir);
    }

    /** @return array{0:int,1:string} */
    private function kipsend(array $args, array $env = []): array
    {
        $cmd = array_merge([PHP_BINARY, dirname(__DIR__, 3) . '/bin/kipsend'], $args);
        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            $env + ['KIP_DATA_DIR' => $this->dir, 'PATH' => getenv('PATH')]);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        return [proc_close($p), $out];
    }

    public function test_setup_without_credentials_names_the_variables(): void
    {
        [$code, $out] = $this->kipsend(['ses:setup', 'us-east-1']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('AWS_ACCESS_KEY_ID', $out);
        $this->assertStringContainsString('AWS_SECRET_ACCESS_KEY', $out);
    }

    public function test_setup_shows_usage_without_a_region_or_with_an_unknown_option(): void
    {
        foreach ([['ses:setup'], ['ses:setup', 'us-east-1', '--topc=x'], ['ses:setup', 'us-east-1', 'eu-west-1']] as $args) {
            [$code, $out] = $this->kipsend($args);
            $this->assertSame(2, $code, $out);
            $this->assertStringContainsString('usage: kipsend ses:setup <region>', $out);
        }
    }

    public function test_subscribe_says_what_to_set(): void
    {
        [$code, $out] = $this->kipsend(['ses:subscribe']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('KIPSEND_SES_TOPIC_ARN', $out);

        $env = ['KIPSEND_SES_TOPIC_ARN' => self::ARN, 'KIPSEND_PROVIDER' => 'ses', 'KIP_BASE_URL' => 'http://mail.example.com'];
        [$code, $out] = $this->kipsend(['ses:subscribe'], $env);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('KIP_BASE_URL', $out);

        [$code, $out] = $this->kipsend(['ses:subscribe'], ['KIPSEND_PROVIDER' => 'postfix', 'KIP_BASE_URL' => 'https://mail.example.com'] + $env);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('KIPSEND_PROVIDER=ses', $out);

        [$code, $out] = $this->kipsend(['ses:subscribe'], ['KIP_BASE_URL' => 'https://mail.example.com'] + $env);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('AWS_ACCESS_KEY_ID', $out);
    }

    public function test_an_unreachable_amazon_ends_both_commands_with_a_message(): void
    {
        // A closed local proxy, so libcurl cannot connect and nothing leaves this machine.
        $env = ['AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 'example-secret', 'https_proxy' => 'http://127.0.0.1:1',
            'KIPSEND_SES_TOPIC_ARN' => self::ARN, 'KIPSEND_PROVIDER' => 'ses', 'KIP_BASE_URL' => 'https://mail.example.com'];
        foreach ([['ses:setup', 'us-east-1'], ['ses:subscribe']] as $args) {
            [$code, $out] = $this->kipsend($args, $env);
            $this->assertSame(1, $code, $out);
            $this->assertStringContainsString('Could not reach Amazon', $out);
            $this->assertStringNotContainsString('Stack trace', $out);
            $this->assertStringNotContainsString('example-secret', $out);
        }
    }

    public function test_the_command_list_names_both(): void
    {
        [$code, $out] = $this->kipsend(['nonsense']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('ses:setup, ses:subscribe', $out);
    }
}
