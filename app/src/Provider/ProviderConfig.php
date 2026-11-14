<?php
namespace App\Provider;

/**
 * Which way mail leaves this install. 'postfix' is the default and means
 * Postfix delivers straight to recipients, exactly as before. 'ses' means
 * Postfix relays through Amazon SES (set up in main.cf, see docs/providers.md)
 * and SES reports outcomes to /events/ses. Every argument has a default so the
 * container can build one with no setup, which keeps old tests untouched.
 */
final class ProviderConfig
{
    private const KNOWN = ['postfix', 'ses'];

    public function __construct(
        public readonly string $name = 'postfix',
        public readonly ?string $topicArn = null,
        public readonly ?string $region = null,
        public readonly string $configurationSet = 'kipsend',
    ) {}

    /** @param array<string,mixed> $k the 'kipsend' config array */
    public static function fromConfig(array $k): self
    {
        $name = strtolower((string) ($k['provider'] ?? 'postfix'));
        if (!in_array($name, self::KNOWN, true)) {
            throw new \InvalidArgumentException("KIPSEND_PROVIDER must be one of: " . implode(', ', self::KNOWN) . " (got '$name').");
        }
        return new self($name, $k['ses_topic_arn'] ?? null, $k['ses_region'] ?? null, (string) ($k['ses_config_set'] ?? 'kipsend'));
    }

    public function isRelay(): bool { return $this->name !== 'postfix'; }
}
