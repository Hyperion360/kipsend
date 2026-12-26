<?php
namespace App\Provider;

/**
 * Which way mail leaves this install. 'postfix' is the default and means
 * Postfix delivers straight to recipients, exactly as before. 'ses' means
 * Postfix relays through Amazon SES (set up in main.cf, see docs/providers.md)
 * and SES reports outcomes to /events/ses. 'acs' means sends go through the
 * Azure Communication Services REST API and Azure Event Grid reports outcomes
 * to /events/acs. Every argument has a default so the container can build one
 * with no setup, which keeps old tests untouched.
 */
final class ProviderConfig
{
    private const KNOWN = ['postfix', 'ses', 'acs'];

    public function __construct(
        public readonly string $name = 'postfix',
        public readonly ?string $topicArn = null,
        public readonly ?string $region = null,
        public readonly string $configurationSet = 'kipsend',
        public readonly ?string $acsEndpoint = null,
        public readonly ?string $acsAccessKey = null,
        public readonly ?string $acsEventsSecret = null,
    ) {}

    /** @param array<string,mixed> $k the 'kipsend' config array */
    public static function fromConfig(array $k): self
    {
        $name = strtolower((string) ($k['provider'] ?? 'postfix'));
        if (!in_array($name, self::KNOWN, true)) {
            throw new \InvalidArgumentException("KIPSEND_PROVIDER must be one of: " . implode(', ', self::KNOWN) . " (got '$name').");
        }
        $acsEndpoint = $k['acs_endpoint'] ?? null;
        if ($acsEndpoint !== null) {
            $acsEndpoint = rtrim(trim((string) $acsEndpoint), '/');
            if ($acsEndpoint === '') {
                $acsEndpoint = null;
            }
        }
        if ($name === 'acs' && $acsEndpoint !== null) {
            self::assertAcsEndpoint($acsEndpoint);
        }
        return new self(
            $name,
            $k['ses_topic_arn'] ?? null,
            $k['ses_region'] ?? null,
            (string) ($k['ses_config_set'] ?? 'kipsend'),
            $acsEndpoint,
            $k['acs_access_key'] ?? null,
            $k['acs_events_secret'] ?? null,
        );
    }

    public function isRelay(): bool { return $this->name !== 'postfix'; }

    /** The SPF include that belongs to the relay provider itself; only meaningful when isRelay(). */
    public function spfInclude(): string
    {
        return $this->name === 'acs' ? 'spf.protection.outlook.com' : 'amazonses.com';
    }

    public function label(): string
    {
        return match ($this->name) {
            'ses' => 'Amazon SES',
            'acs' => 'Azure Communication Services',
            default => 'Postfix',
        };
    }

    /** A bad host must not send the access key's signature somewhere else. */
    private static function assertAcsEndpoint(string $url): void
    {
        $p = parse_url($url);
        $ok = is_array($p) && ($p['scheme'] ?? '') === 'https'
            && !isset($p['user']) && !isset($p['pass']) && !isset($p['port']) && !isset($p['query']) && !isset($p['fragment'])
            && in_array($p['path'] ?? '', ['', '/'], true)
            && preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.communication\.azure\.com$/D', strtolower($p['host'] ?? '')) === 1;
        if (!$ok) {
            throw new \InvalidArgumentException('KIPSEND_ACS_ENDPOINT must look like https://<resource>.communication.azure.com');
        }
    }
}
