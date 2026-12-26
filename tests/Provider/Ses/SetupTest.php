<?php // tests/Provider/Ses/SetupTest.php
namespace App\Tests\Provider\Ses;

use App\Provider\Https;
use App\Provider\Ses\{Setup, SigV4};
use PHPUnit\Framework\TestCase;

/** A fake $http stands in for Amazon; nothing here opens a connection. */
final class SetupTest extends TestCase
{
    private const KEY = 'AKIAIOSFODNN7EXAMPLE';
    private const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
    private const TOKEN = 'example+session/token==';
    private const ARN = 'arn:aws:sns:us-east-1:123456789012:kipsend-events';

    /** @var list<array{op:string,method:string,url:string,headers:array<string,string>,body:string}> */
    private array $calls = [];

    /** @param array<string,array{status:int,body:string,headers?:array<string,string>}> $answers by operation */
    private function setupWith(array $answers = []): Setup
    {
        $this->calls = [];
        $answers += [
            'CreateTopic' => $this->ok('<CreateTopicResponse><CreateTopicResult><TopicArn>' . self::ARN . '</TopicArn></CreateTopicResult></CreateTopicResponse>'),
            'GetTopicAttributes' => $this->policy($this->defaultPolicy()),
            'SetTopicAttributes' => $this->ok('<SetTopicAttributesResponse/>'),
            'CreateConfigurationSet' => $this->ok(''),
            'CreateConfigurationSetEventDestination' => $this->ok(''),
            'CreateEmailIdentity' => $this->ok($this->identity()),
            'GetEmailIdentity' => $this->ok($this->identity()),
            'Subscribe' => $this->ok('<SubscribeResponse><SubscribeResult><SubscriptionArn>pending confirmation</SubscriptionArn></SubscribeResult></SubscribeResponse>'),
        ];
        $http = function (string $method, string $url, array $headers, string $body) use ($answers): array {
            $op = $this->operation($method, $url, $body);
            $this->calls[] = compact('op', 'method', 'url', 'headers', 'body');
            return $answers[$op];
        };
        return new Setup(new SigV4(self::KEY, self::SECRET, self::TOKEN), $http, 'us-east-1');
    }

    private function operation(string $method, string $url, string $body): string
    {
        if (str_starts_with($url, 'https://sns.us-east-1.amazonaws.com/')) {
            parse_str($body, $form);
            return $form['Action'];
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        return match (true) {
            str_ends_with($path, '/event-destinations') => 'CreateConfigurationSetEventDestination',
            $path === '/v2/email/configuration-sets' => 'CreateConfigurationSet',
            $path === '/v2/email/identities' => 'CreateEmailIdentity',
            $method === 'GET' && str_starts_with($path, '/v2/email/identities/') => 'GetEmailIdentity',
        };
    }

    private function ok(string $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    private function identity(): string
    {
        return '{"DkimAttributes":{"SigningAttributesOrigin":"AWS_SES","Tokens":["tok1","tok2","tok3"]},"IdentityType":"DOMAIN"}';
    }

    private function defaultPolicy(): string
    {
        return '{"Version":"2008-10-17","Id":"__default_policy_ID","Statement":[{"Sid":"__default_statement_ID","Effect":"Allow","Principal":{"AWS":"*"},"Action":["SNS:Publish"],"Resource":"' . self::ARN . '","Condition":{}}]}';
    }

    private function policy(string $policy): array
    {
        return $this->ok('<GetTopicAttributesResponse xmlns="https://sns.amazonaws.com/doc/2010-03-31/"><GetTopicAttributesResult><Attributes>'
            . '<entry><key>Owner</key><value>123456789012</value></entry>'
            . '<entry><key>Policy</key><value>' . htmlspecialchars($policy, ENT_XML1 | ENT_QUOTES) . '</value></entry>'
            . '</Attributes></GetTopicAttributesResult></GetTopicAttributesResponse>');
    }

    private function snsError(int $status, string $code, string $message = 'no'): array
    {
        return ['status' => $status, 'body' => "<ErrorResponse><Error><Type>Sender</Type><Code>$code</Code><Message>$message</Message></Error><RequestId>r</RequestId></ErrorResponse>"];
    }

    /** SES names the error in a header; some responses carry it in the body instead. */
    private function sesError(int $status, string $code, string $message = 'no'): array
    {
        return ['status' => $status, 'headers' => ['x-amzn-errortype' => "$code:http://internal.amazon.com/coral/"], 'body' => json_encode(['message' => $message])];
    }

    /** @return list<string> */
    private function ops(): array
    {
        return array_column($this->calls, 'op');
    }

    private function call(string $op): array
    {
        return $this->calls[array_search($op, $this->ops(), true)];
    }

    /** @return array<string,string> */
    private function form(string $op): array
    {
        parse_str($this->call($op)['body'], $form);
        return $form;
    }

    private function failure(callable $do): string
    {
        try {
            $do();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $this->fail('expected a failure');
    }

    public function testAnUnreachableEndpointIsStatusZero(): void
    {
        // The real HTTP call, against a closed local port: no response, and no exception.
        $this->assertSame(['status' => 0, 'body' => '', 'headers' => []], Https::request('GET', 'https://127.0.0.1:1/', [], ''));
    }

    public function test_a_fresh_account_is_set_up_in_order_with_the_documented_bodies(): void
    {
        $out = $this->setupWith()->run('kipsend-events', 'kipsend', ['example.com', 'example.org']);

        $this->assertSame(['CreateTopic', 'GetTopicAttributes', 'SetTopicAttributes', 'CreateConfigurationSet',
            'CreateConfigurationSetEventDestination', 'CreateEmailIdentity', 'CreateEmailIdentity'], $this->ops());
        $this->assertSame(['Action' => 'CreateTopic', 'Name' => 'kipsend-events', 'Version' => '2010-03-31'], $this->form('CreateTopic'));
        $this->assertSame(['Action' => 'GetTopicAttributes', 'TopicArn' => self::ARN, 'Version' => '2010-03-31'], $this->form('GetTopicAttributes'));

        $set = $this->form('SetTopicAttributes');
        $this->assertSame('Policy', $set['AttributeName']);
        $this->assertSame(self::ARN, $set['TopicArn']);
        $policy = json_decode($set['AttributeValue'], true);
        $this->assertSame('__default_policy_ID', $policy['Id']);
        $this->assertSame(['__default_statement_ID', 'kipsend-ses-publish'], array_column($policy['Statement'], 'Sid'));
        $this->assertStringContainsString('"Condition":{}', $set['AttributeValue'], 'an empty object must not turn into a list');
        $this->assertSame([
            'Sid' => 'kipsend-ses-publish',
            'Effect' => 'Allow',
            'Principal' => ['Service' => 'ses.amazonaws.com'],
            'Action' => 'sns:Publish',
            'Resource' => self::ARN,
            'Condition' => ['StringEquals' => [
                'AWS:SourceAccount' => '123456789012',
                'AWS:SourceArn' => 'arn:aws:ses:us-east-1:123456789012:configuration-set/kipsend',
            ]],
        ], $policy['Statement'][1]);

        $this->assertSame('https://email.us-east-1.amazonaws.com/v2/email/configuration-sets', $this->call('CreateConfigurationSet')['url']);
        $this->assertSame(['ConfigurationSetName' => 'kipsend'], json_decode($this->call('CreateConfigurationSet')['body'], true));
        $destination = $this->call('CreateConfigurationSetEventDestination');
        $this->assertSame('https://email.us-east-1.amazonaws.com/v2/email/configuration-sets/kipsend/event-destinations', $destination['url']);
        $this->assertSame([
            'EventDestinationName' => 'kipsend-sns',
            'EventDestination' => [
                'Enabled' => true,
                'MatchingEventTypes' => ['SEND', 'DELIVERY', 'BOUNCE', 'COMPLAINT', 'DELIVERY_DELAY', 'REJECT'],
                'SnsDestination' => ['TopicArn' => self::ARN],
            ],
        ], json_decode($destination['body'], true));
        $this->assertSame(['EmailIdentity' => 'example.com'], json_decode($this->calls[5]['body'], true));
        $this->assertSame(['EmailIdentity' => 'example.org'], json_decode($this->calls[6]['body'], true));

        foreach ($this->calls as $c) {
            $service = str_contains($c['url'], '//sns.') ? 'sns' : 'ses';
            $this->assertStringContainsString("/us-east-1/$service/aws4_request", $c['headers']['Authorization']);
            $this->assertSame(self::TOKEN, $c['headers']['X-Amz-Security-Token']);
        }
        $this->assertSame(self::ARN, $out['topic_arn']);
        $this->assertFalse($out['destination_existed']);
        $this->assertSame('SNS topic, SES configuration set and event destination are in place.', Setup::summary($out, 'kipsend'));
        $this->assertSame(['example.com', 'example.org'], array_keys($out['domains']));
        $this->assertSame(['name' => 'tok1._domainkey.example.com', 'value' => 'tok1.dkim.amazonses.com'], $out['domains']['example.com'][0]);
        $this->assertCount(3, $out['domains']['example.org']);
    }

    public function test_a_second_run_succeeds_keeps_other_statements_and_shows_dkim_again(): void
    {
        $existing = json_encode(['Version' => '2012-10-17', 'Statement' => [
            ['Sid' => 'kipsend-ses-publish', 'Effect' => 'Allow', 'Principal' => ['Service' => 'ses.amazonaws.com'], 'Action' => 'sns:Publish', 'Resource' => 'old'],
            ['Sid' => 'added-by-hand', 'Effect' => 'Allow', 'Principal' => ['AWS' => '210987654321'], 'Action' => 'sns:Subscribe', 'Resource' => self::ARN],
        ]]);
        $out = $this->setupWith([
            'GetTopicAttributes' => $this->policy($existing),
            'CreateConfigurationSet' => $this->sesError(400, 'AlreadyExistsException'),
            'CreateConfigurationSetEventDestination' => ['status' => 400, 'body' => '{"__type":"com.amazonaws.sesv2#AlreadyExistsException"}'],
            'CreateEmailIdentity' => $this->sesError(400, 'AlreadyExistsException'),
            'GetEmailIdentity' => $this->ok('{"DkimAttributes":{"SigningHostedZone":"dkim.eu-south-1.amazonses.com","Tokens":["tok1"]}}'),
        ])->run('kipsend-events', 'kipsend', ['example.com']);

        $policy = json_decode($this->form('SetTopicAttributes')['AttributeValue'], true);
        $this->assertSame(['added-by-hand', 'kipsend-ses-publish'], array_column($policy['Statement'], 'Sid'));
        $this->assertSame(self::ARN, $policy['Statement'][1]['Resource']);
        $get = $this->call('GetEmailIdentity');
        $this->assertSame(['GET', 'https://email.us-east-1.amazonaws.com/v2/email/identities/example.com', ''], [$get['method'], $get['url'], $get['body']]);
        $this->assertSame([['name' => 'tok1._domainkey.example.com', 'value' => 'tok1.dkim.eu-south-1.amazonses.com']], $out['domains']['example.com']);
    }

    public function test_an_existing_event_destination_is_reported_as_not_changed(): void
    {
        $out = $this->setupWith(['CreateConfigurationSetEventDestination' => $this->sesError(400, 'AlreadyExistsException')])
            ->run('kipsend-events', 'kipsend', []);
        $this->assertTrue($out['destination_existed']);
        $summary = Setup::summary($out, 'kipsend');
        $this->assertStringContainsString('was NOT changed', $summary);
        $this->assertStringContainsString('Check in SES', $summary);
        $this->assertStringContainsString(self::ARN, $summary);
        $this->assertStringContainsString('kipsend-sns', $summary);
        $this->assertStringNotContainsString('event destination are in place', $summary);
    }

    public function test_an_identity_with_its_own_key_gets_no_cname_records(): void
    {
        $out = $this->setupWith(['CreateEmailIdentity' => $this->ok('{"DkimAttributes":{"SigningAttributesOrigin":"EXTERNAL","Tokens":["selector1"]}}')])
            ->run('kipsend-events', 'kipsend', ['example.com']);
        $this->assertSame([], $out['domains']['example.com']);
    }

    public function test_the_same_status_with_another_error_name_fails(): void
    {
        $setup = $this->setupWith(['CreateConfigurationSet' => $this->sesError(400, 'BadRequestException')]);
        $message = $this->failure(fn() => $setup->run('kipsend-events', 'kipsend', ['example.com']));
        $this->assertStringContainsString('CreateConfigurationSet', $message);
        $this->assertStringContainsString('BadRequestException', $message);
        $this->assertSame('CreateConfigurationSet', $this->ops()[array_key_last($this->ops())]);
    }

    public function test_a_403_stops_at_once_with_the_error_code(): void
    {
        $setup = $this->setupWith(['CreateTopic' => $this->snsError(403, 'AuthorizationError')]);
        $message = $this->failure(fn() => $setup->run('kipsend-events', 'kipsend', ['example.com']));
        $this->assertStringContainsString('CreateTopic', $message);
        $this->assertStringContainsString('AuthorizationError', $message);
        $this->assertSame(['CreateTopic'], $this->ops());
    }

    public function test_a_policy_that_cannot_be_read_is_never_overwritten(): void
    {
        $unreadable = [
            'no Policy attribute' => $this->ok('<GetTopicAttributesResponse><GetTopicAttributesResult><Attributes/></GetTopicAttributesResult></GetTopicAttributesResponse>'),
            'not JSON' => $this->policy('not json'),
            'no Statement' => $this->policy('{"Version":"2012-10-17"}'),
            'not XML' => $this->ok('<<<'),
        ];
        foreach ($unreadable as $case => $answer) {
            $setup = $this->setupWith(['GetTopicAttributes' => $answer]);
            $this->assertStringContainsString('policy', $this->failure(fn() => $setup->run('kipsend-events', 'kipsend', [])), $case);
            $this->assertSame(['CreateTopic', 'GetTopicAttributes'], $this->ops(), $case);
        }
    }

    public function test_a_transport_failure_stops_with_a_clear_message(): void
    {
        $setup = $this->setupWith(['CreateTopic' => ['status' => 0, 'body' => '']]);
        $message = $this->failure(fn() => $setup->run('kipsend-events', 'kipsend', []));
        $this->assertStringContainsString('Could not reach Amazon', $message);
        $this->assertStringContainsString('CreateTopic', $message);
        $this->assertCount(1, $this->calls);
    }

    public function test_the_secret_and_the_session_token_never_appear_in_output_or_errors(): void
    {
        $echo = self::SECRET . ' ' . self::TOKEN;
        $text = json_encode($this->setupWith()->run('kipsend-events', 'kipsend', ['example.com']));
        foreach ([
            ['CreateTopic' => $this->snsError(403, 'InvalidSecurity', $echo)],
            ['CreateTopic' => $this->snsError(403, $echo, $echo)],
            ['CreateTopic' => ['status' => 500, 'body' => $echo]],
            ['CreateConfigurationSet' => $this->sesError(403, 'AccessDeniedException', $echo)],
        ] as $answers) {
            $setup = $this->setupWith($answers);
            try {
                $setup->run('kipsend-events', 'kipsend', ['example.com']);
                $this->fail('expected a failure');
            } catch (\RuntimeException $e) {
                $text .= $e->getMessage() . $e->getPrevious()?->getMessage();
            }
        }
        foreach ([self::SECRET, self::TOKEN, 'K7MDENG', 'session/token'] as $secret) {
            $this->assertStringNotContainsString($secret, str_replace('\\/', '/', $text));
        }
    }

    public function test_names_that_would_change_a_url_are_refused_before_any_request(): void
    {
        $bad = [['a topic', 'kipsend', []], ['topic.fifo', 'kipsend', []], ['t', 'a/b', []], ['t', str_repeat('a', 65), []],
            ['t', 'kipsend', ['example.com/x']], ['t', 'kipsend', ['..']]];
        foreach ($bad as [$topic, $set, $domains]) {
            $setup = $this->setupWith();
            $this->failure(fn() => $setup->run($topic, $set, $domains));
            $this->assertSame([], $this->calls, "$topic $set " . implode(',', $domains));
        }
        foreach (['', 'us-east-1.evil.test', 'us-east-1/', "us-east-1\n"] as $region) {
            $this->failure(fn() => new Setup(new SigV4(self::KEY, self::SECRET, null), fn() => [], $region));
        }
    }

    public function test_a_create_topic_reply_without_an_arn_stops_before_anything_else(): void
    {
        $setup = $this->setupWith(['CreateTopic' => $this->ok('<CreateTopicResponse/>')]);
        $this->assertStringContainsString('did not return the ARN', $this->failure(fn() => $setup->run('kipsend-events', 'kipsend', [])));
        $this->assertSame(['CreateTopic'], $this->ops());
    }

    public function test_subscribe_sends_https_and_the_endpoint(): void
    {
        $out = $this->setupWith()->subscribe(self::ARN, 'https://mail.example.com/events/ses');
        $this->assertSame('pending confirmation', $out);
        $this->assertSame(['Subscribe'], $this->ops());
        $this->assertEquals(['Action' => 'Subscribe', 'Endpoint' => 'https://mail.example.com/events/ses', 'Protocol' => 'https',
            'TopicArn' => self::ARN, 'Version' => '2010-03-31'], $this->form('Subscribe'));
    }

    public function test_subscribe_refuses_plain_http_and_a_topic_from_another_region(): void
    {
        $setup = $this->setupWith();
        $this->failure(fn() => $setup->subscribe(self::ARN, 'http://mail.example.com/events/ses'));
        $this->failure(fn() => $setup->subscribe('arn:aws:sns:eu-west-1:123456789012:t', 'https://mail.example.com/events/ses'));
        $this->assertSame([], $this->calls);
        $this->assertSame('us-east-1', Setup::regionOfTopic(self::ARN));
        $this->assertStringContainsString('KIPSEND_SES_TOPIC_ARN', $this->failure(fn() => Setup::regionOfTopic('kipsend-events')));
    }
}
