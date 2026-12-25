<?php // app/src/Provider/Ses/Setup.php
namespace App\Provider\Ses;

/**
 * Creates the SNS and SES resources relay mode needs, over the AWS APIs.
 * Every step is safe to repeat. Errors name the operation and Amazon's error
 * code only: never a request header, and never the response text, which can
 * echo what was sent.
 */
final class Setup
{
    private const SID = 'kipsend-ses-publish';
    private const DESTINATION = 'kipsend-sns';
    private const EVENTS = ['SEND', 'DELIVERY', 'BOUNCE', 'COMPLAINT', 'DELIVERY_DELAY', 'REJECT'];
    private const EXISTS = 'AlreadyExistsException';
    private const NAME = '[A-Za-z0-9_-]';

    /** @param callable(string,string,array<string,string>,string):array{status:int,body:string,headers?:array<string,string>} $http status 0 means no response */
    public function __construct(private SigV4 $signer, private $http, private string $region)
    {
        // The region becomes part of the host name, so nothing else may get in.
        if (preg_match('/^[a-z]{2}(-gov)?-[a-z]+-\d{1,2}$/D', $region) !== 1) {
            throw new \InvalidArgumentException('That is not an AWS region. Use a name such as us-east-1.');
        }
    }

    public static function regionOfTopic(string $arn): string
    {
        if (preg_match('/^arn:aws[a-z-]*:sns:([a-z0-9-]+):\d{12}:' . self::NAME . '{1,256}$/D', $arn, $m) !== 1) {
            throw new \InvalidArgumentException('KIPSEND_SES_TOPIC_ARN is not the ARN of an SNS topic.');
        }
        return $m[1];
    }

    /**
     * @param list<string> $domains
     * @return array{topic_arn:string,destination_existed:bool,domains:array<string,list<array{name:string,value:string}>>}
     */
    public function run(string $topic, string $configSet, array $domains): array
    {
        if (preg_match('/^' . self::NAME . '{1,256}$/D', $topic) !== 1) {
            throw new \InvalidArgumentException('A topic name takes up to 256 letters, digits, hyphens and underscores.');
        }
        if (preg_match('/^' . self::NAME . '{1,64}$/D', $configSet) !== 1) {
            throw new \InvalidArgumentException('A configuration set name takes up to 64 letters, digits, hyphens and underscores.');
        }
        foreach ($domains as $domain) {
            if (preg_match('/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)+$/D', $domain) !== 1) {
                throw new \InvalidArgumentException("Not a domain name SES can take: $domain");
            }
        }

        $arn = self::tag($this->sns('CreateTopic', ['Name' => $topic]), 'TopicArn');
        if (preg_match('/^arn:(aws[a-z-]*):sns:' . $this->region . ':(\d{12}):' . $topic . '$/D', $arn, $m) !== 1) {
            throw new \RuntimeException('CreateTopic did not return the ARN of the topic.');
        }
        [, $partition, $account] = $m;

        $policy = self::readPolicy($this->sns('GetTopicAttributes', ['TopicArn' => $arn]));
        $policy->Statement = [
            ...array_values(array_filter($policy->Statement, fn($s) => ($s->Sid ?? null) !== self::SID)),
            [
                'Sid' => self::SID,
                'Effect' => 'Allow',
                'Principal' => ['Service' => 'ses.amazonaws.com'],
                'Action' => 'sns:Publish',
                'Resource' => $arn,
                'Condition' => ['StringEquals' => [
                    'AWS:SourceAccount' => $account,
                    'AWS:SourceArn' => "arn:$partition:ses:{$this->region}:$account:configuration-set/$configSet",
                ]],
            ],
        ];
        $this->sns('SetTopicAttributes', [
            'TopicArn' => $arn,
            'AttributeName' => 'Policy',
            'AttributeValue' => json_encode($policy, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);

        $this->ses('CreateConfigurationSet', 'POST', 'configuration-sets', ['ConfigurationSetName' => $configSet]);
        // An existing destination is not updated, so it may still point somewhere else.
        $destinationExisted = null === $this->ses('CreateConfigurationSetEventDestination', 'POST', "configuration-sets/$configSet/event-destinations", [
            'EventDestinationName' => self::DESTINATION,
            'EventDestination' => ['Enabled' => true, 'MatchingEventTypes' => self::EVENTS, 'SnsDestination' => ['TopicArn' => $arn]],
        ]);

        $records = [];
        foreach ($domains as $domain) {
            $identity = $this->ses('CreateEmailIdentity', 'POST', 'identities', ['EmailIdentity' => $domain])
                ?? $this->ses('GetEmailIdentity', 'GET', 'identities/' . rawurlencode($domain));
            $records[$domain] = self::dkimRecords($domain, (string) $identity);
        }
        return ['topic_arn' => $arn, 'destination_existed' => $destinationExisted, 'domains' => $records];
    }

    /** What the operator is told about the result of run(). */
    public static function summary(array $out, string $configSet): string
    {
        if (!$out['destination_existed']) return 'SNS topic, SES configuration set and event destination are in place.';
        return "SNS topic and SES configuration set are in place.\n\n"
            . 'WARNING: the event destination ' . self::DESTINATION . " already existed and was NOT changed.\n"
            . "Check in SES, under configuration set $configSet, that it is enabled and publishes to\n"
            . "{$out['topic_arn']}\n"
            . 'If it points at another topic, bounces and complaints will not reach Kipsend.';
    }

    /** @return string the subscription ARN, or "pending confirmation" until the endpoint answers Amazon */
    public function subscribe(string $topicArn, string $endpoint): string
    {
        if (self::regionOfTopic($topicArn) !== $this->region) {
            throw new \InvalidArgumentException('The topic is in another region.');
        }
        if (!str_starts_with($endpoint, 'https://')) {
            throw new \InvalidArgumentException('The events endpoint must be an https URL.');
        }
        return self::tag($this->sns('Subscribe', ['TopicArn' => $topicArn, 'Protocol' => 'https', 'Endpoint' => $endpoint]), 'SubscriptionArn');
    }

    /** The real transport. @return array{status:int,body:string,headers:array<string,string>} */
    public static function curl(string $method, string $url, array $headers, string $body): array
    {
        $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => array_map(fn($k, $v) => "$k: $v", array_keys($headers), array_values($headers)),
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ] + ($method === 'GET' ? [] : [CURLOPT_POSTFIELDS => $body]));
        $out = curl_exec($ch);
        $status = $out === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'body' => (string) $out, 'headers' => $respHeaders];
    }

    /** One SNS Query API action. @param array<string,string> $params */
    private function sns(string $action, array $params): string
    {
        $body = http_build_query(['Action' => $action] + $params + ['Version' => '2010-03-31'], '', '&', PHP_QUERY_RFC3986);
        return (string) $this->send($action, 'sns', 'POST', "https://sns.{$this->region}.amazonaws.com/",
            ['Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'], $body);
    }

    /** One SES API v2 operation; null when the thing to create is already there. */
    private function ses(string $operation, string $method, string $path, ?array $json = null): ?string
    {
        return $this->send($operation, 'ses', $method, "https://email.{$this->region}.amazonaws.com/v2/email/$path",
            $json === null ? [] : ['Content-Type' => 'application/json'],
            $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function send(string $operation, string $service, string $method, string $url, array $headers, string $body): ?string
    {
        $headers = $this->signer->headers($method, $url, $headers, $body, $this->region, $service, time());
        $response = ($this->http)($method, $url, $headers, $body);
        if ($response['status'] === 0) {
            throw new \RuntimeException("Could not reach Amazon for $operation. Check the region and this server's outbound HTTPS.");
        }
        if ($response['status'] >= 200 && $response['status'] < 300) return $response['body'];
        $code = self::errorCode($response);
        if ($code === self::EXISTS) return null;
        throw new \RuntimeException("$operation failed: " . ($code ?? 'no error code') . " (HTTP {$response['status']}).");
    }

    /**
     * SES (JSON) names the error in the x-amzn-errortype header or a __type or code
     * field; SNS (XML) in <Code>. Anything that does not look like a name is dropped.
     */
    private static function errorCode(array $response): ?string
    {
        $json = json_decode($response['body'], true);
        $code = $response['headers']['x-amzn-errortype']
            ?? (is_array($json) ? ($json['__type'] ?? $json['code'] ?? null) : self::tag($response['body'], 'Code'));
        if (!is_string($code)) return null;
        $code = explode(':', $code, 2)[0];
        $hash = strpos($code, '#');
        if ($hash !== false) $code = substr($code, $hash + 1);
        return preg_match('/^[A-Za-z][A-Za-z0-9.]{0,80}$/D', $code) === 1 ? $code : null;
    }

    private static function xml(string $body): ?\DOMDocument
    {
        if ($body === '') return null;
        $dom = new \DOMDocument();
        return @$dom->loadXML($body, LIBXML_NONET) ? $dom : null;
    }

    /** Text of the first element with this name, or '' when there is none. */
    private static function tag(string $body, string $name): string
    {
        return trim((string) self::xml($body)?->getElementsByTagName($name)->item(0)?->textContent);
    }

    /** The topic's access policy. Anything unreadable stops here, so it is never overwritten. */
    private static function readPolicy(string $body): \stdClass
    {
        foreach (self::xml($body)?->getElementsByTagName('entry') ?? [] as $entry) {
            if ($entry->getElementsByTagName('key')->item(0)?->textContent !== 'Policy') continue;
            // Decoded as objects so that an empty {} is written back as {}, not [].
            $policy = json_decode((string) $entry->getElementsByTagName('value')->item(0)?->textContent);
            if ($policy instanceof \stdClass && isset($policy->Statement)) {
                if ($policy->Statement instanceof \stdClass) $policy->Statement = [$policy->Statement];
                if (is_array($policy->Statement)) return $policy;
            }
        }
        throw new \RuntimeException('Could not read the current access policy of the topic, so it was left as it is.');
    }

    /** @return list<array{name:string,value:string}> the Easy DKIM CNAMEs; empty for an identity with its own key */
    private static function dkimRecords(string $domain, string $body): array
    {
        $dkim = json_decode($body, true)['DkimAttributes'] ?? null;
        if (!is_array($dkim) || ($dkim['SigningAttributesOrigin'] ?? null) === 'EXTERNAL') return [];
        // Some regions publish keys under their own zone, which Amazon names here.
        $zone = $dkim['SigningHostedZone'] ?? null;
        if (!is_string($zone) || preg_match('/^[a-z0-9.-]+$/D', $zone) !== 1) $zone = 'dkim.amazonses.com';
        $records = [];
        foreach ((array) ($dkim['Tokens'] ?? []) as $token) {
            if (!is_string($token) || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $token) !== 1) continue;
            $records[] = ['name' => "$token._domainkey.$domain", 'value' => "$token.$zone"];
        }
        return $records;
    }
}
