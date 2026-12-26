<?php // tests/Provider/Ses/BinTest.php
namespace App\Tests\Provider\Ses;

use App\Tests\Support\FakeHttps;
use PHPUnit\Framework\TestCase;

/**
 * bin/kipsend ses:* run as a process. Cases either stop before a request, or send
 * theirs to a port or a stand-in on this machine: nothing reaches Amazon.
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
    private function kipsend(array $args, array $env = [], array $php = []): array
    {
        $cmd = array_merge([PHP_BINARY], $php, [dirname(__DIR__, 3) . '/bin/kipsend'], $args);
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

    public function test_setup_and_subscribe_succeed_and_say_what_to_do_next(): void
    {
        $this->kipsend(['nonsense']); // creates the schema
        $db = new \PDO('sqlite:' . $this->dir . '/data.sqlite');
        $db->exec("INSERT INTO domains (name, status, bounce_domain, created_at) VALUES ('example.com','active','bounce.example.com','2026-01-01 00:00:00'), ('pending.example','pending','bounce.pending.example','2026-01-01 00:00:00')");
        $policy = htmlspecialchars('{"Version":"2008-10-17","Statement":[]}', ENT_XML1 | ENT_QUOTES);
        $amazon = new FakeHttps(['sns.us-east-1.amazonaws.com', 'email.us-east-1.amazonaws.com'], [
            'CreateTopic' => ['status' => 200, 'body' => '<R><TopicArn>' . self::ARN . '</TopicArn></R>'],
            'GetTopicAttributes' => ['status' => 200, 'body' => "<R><entry><key>Policy</key><value>$policy</value></entry></R>"],
            'SetTopicAttributes' => ['status' => 200],
            'POST /v2/email/configuration-sets' => ['status' => 200],
            'POST /v2/email/configuration-sets/kipsend/event-destinations' => ['status' => 200],
            'POST /v2/email/identities' => ['status' => 200, 'body' => '{"DkimAttributes":{"SigningAttributesOrigin":"AWS_SES","Tokens":["tok1"]}}'],
            'Subscribe' => ['status' => 200, 'body' => '<R><SubscriptionArn>pending confirmation</SubscriptionArn></R>'],
        ]);
        try {
            $env = ['AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 'example-secret'] + $amazon->env();

            [$code, $out] = $this->kipsend(['ses:setup', 'us-east-1'], $env, $amazon->phpOptions());
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString("KIPSEND_PROVIDER=ses\nKIPSEND_SES_REGION=us-east-1\nKIPSEND_SES_TOPIC_ARN=" . self::ARN . "\nKIPSEND_SES_CONFIG_SET=kipsend\n", $out);
            $this->assertStringContainsString("DKIM records to publish for example.com:\n  CNAME  tok1._domainkey.example.com  ->  tok1.dkim.amazonses.com\n", $out);
            // Only active domains are added to SES.
            $this->assertStringNotContainsString('pending.example', $out . json_encode($amazon->requests()));
            $this->assertStringNotContainsString('example-secret', $out . json_encode($amazon->requests()));

            $env += ['KIPSEND_SES_TOPIC_ARN' => self::ARN, 'KIPSEND_PROVIDER' => 'ses', 'KIP_BASE_URL' => 'https://mail.example.com/'];
            [$code, $out] = $this->kipsend(['ses:subscribe'], $env, $amazon->phpOptions());
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('Amazon SNS was asked to subscribe https://mail.example.com/events/ses.', $out);
            $requests = $amazon->requests();
            parse_str(end($requests)['body'], $subscribed);
            $this->assertSame(['Subscribe', 'https://mail.example.com/events/ses'], [$subscribed['Action'], $subscribed['Endpoint']]);
        } finally {
            $amazon->stop();
        }
    }

    public function test_the_command_list_names_both(): void
    {
        [$code, $out] = $this->kipsend(['nonsense']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('ses:setup, ses:subscribe', $out);
    }
}
