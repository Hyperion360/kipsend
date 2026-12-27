<?php
// KIP_DATA_DIR repoints the three SQLite databases at one writable directory
// outside the app: required when the app runs from an embedded, read-only
// artifact (kip build), and convenient under containers. Unset, everything
// stays in app/ beside this file.
$dataDir = getenv('KIP_DATA_DIR') ?: __DIR__ . '/app';
// An on/off switch: 1, true, yes or on, in any case. Anything else is off.
$isOn = static fn (string|false $value): bool => in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
return [
    'env'     => getenv('KIP_ENV') ?: 'prod', // prod default, D4 info-disclosure rule
    'db'      => ['dsn' => 'sqlite:' . $dataDir . '/data.sqlite'],
    'log_db'  => ['dsn' => 'sqlite:' . $dataDir . '/logs.sqlite', 'retention_days' => 30],
    'cache_db' => ['dsn' => 'sqlite:' . $dataDir . '/cache.sqlite', 'ttl_seconds' => 3600],
    'app_dir' => __DIR__ . '/app',
    'trusted_proxy' => (bool) getenv('KIP_TRUSTED_PROXY'),
    // The session cookie's SameSite attribute: Lax (default), Strict, or None.
    // None forces the Secure flag; hosts enabling Sign in with Apple need it
    // because Apple's form_post callback is a cross-site POST.
    'session_cookie_samesite' => getenv('KIP_SESSION_SAMESITE') ?: 'Lax',
    'kipsend' => [
        'sendmail' => getenv('KIPSEND_SENDMAIL') ?: '/usr/sbin/sendmail',
        // How mail leaves: 'postfix' (default, direct delivery), 'ses' (relay through
        // Amazon SES) or 'acs' (Azure Communication Services REST, see docs/providers.md).
        'provider' => getenv('KIPSEND_PROVIDER') ?: 'postfix',
        'ses_topic_arn' => getenv('KIPSEND_SES_TOPIC_ARN') ?: null,
        'ses_region' => getenv('KIPSEND_SES_REGION') ?: null,
        'ses_config_set' => getenv('KIPSEND_SES_CONFIG_SET') ?: 'kipsend',
        // Azure Communication Services (provider 'acs'). The endpoint looks like
        // https://<resource>.communication.azure.com; the access key comes from the
        // resource's Keys page; the events secret must match the Event Grid
        // subscription's X-Kipsend-Events-Key delivery header.
        'acs_endpoint' => getenv('KIPSEND_ACS_ENDPOINT') ?: null,
        'acs_access_key' => getenv('KIPSEND_ACS_ACCESS_KEY') ?: null,
        'acs_events_secret' => getenv('KIPSEND_ACS_EVENTS_SECRET') ?: null,
        // Signs unsubscribe links. Unset, requests with "unsubscribe": true are refused.
        'secret' => getenv('KIPSEND_SECRET') ?: null,
        // Optional content scorer: a class implementing App\Mail\Content\ContentScorer (docs/content-scoring.md).
        // Unset, scoring is off. The bundled App\Mail\Content\PhraseListScorer reads the phrase list below.
        'content_scorer' => getenv('KIPSEND_CONTENT_SCORER') ?: null,
        'spam_phrases_file' => getenv('KIPSEND_SPAM_PHRASES_FILE') ?: null,
        // Lets the send API accept 'attachments'. Off unless set to 1, true, yes or on.
        'attachments' => $isOn(getenv('KIPSEND_ATTACHMENTS')),
        // Optional MTA-STS records and checks. The mode is testing, enforce or none; anything else is testing.
        'mta_sts' => $isOn(getenv('KIPSEND_MTA_STS')),
        'mta_sts_mode' => getenv('KIPSEND_MTA_STS_MODE') ?: 'testing',
        'recipient_hourly_cap' => 5, // messages to one address per rolling hour, all keys together
        // DNS and server health checks. server_ip is the public address mail leaves from;
        // helo_name is the name Postfix announces (its reverse DNS must match it).
        'server_ip' => getenv('KIPSEND_SERVER_IP') ?: '',
        'helo_name' => getenv('KIPSEND_HELO_NAME') ?: '',
        // Private DKIM keys (0600) and the generated KeyTable / SigningTable files.
        'dkim_dir' => getenv('KIPSEND_DKIM_DIR') ?: $dataDir . '/dkim',
        // "host:port" targets for the outbound port 25 test; the first one reached is enough.
        'probe_hosts' => ['gmail-smtp-in.l.google.com:25'],
        // Operations layer (bin/kipsend-cron). Alerts leave on two independent paths:
        // an email through the local sendmail and a plain-text HTTP POST (ntfy-style).
        'alert_email' => getenv('KIPSEND_ALERT_EMAIL') ?: '',
        'alert_from' => getenv('KIPSEND_ALERT_FROM') ?: (getenv('KIPSEND_HELO_NAME') ? 'alerts@' . getenv('KIPSEND_HELO_NAME') : ''),
        'alert_webhook_url' => getenv('KIPSEND_ALERT_WEBHOOK_URL') ?: '',
        // Generated Postfix throttle files land here; the deploy script reloads Postfix.
        'postfix_dir' => getenv('KIPSEND_POSTFIX_DIR') ?: $dataDir . '/postfix',
        // Suppression table for Postfix (postfix_dir/kipsend-suppressed). Set postmap_bin
        // (for example /usr/sbin/postmap) to let the hourly cron rebuild its hash file;
        // left empty the app only writes the text file and never runs postmap.
        'postmap_bin' => getenv('KIPSEND_POSTMAP_BIN') ?: '',
        'postqueue_bin' => getenv('KIPSEND_POSTQUEUE_BIN') ?: 'postqueue', // read-only queue size on the health page
        // Outgoing webhooks require https. Set true only on a dev machine to allow http:// URLs.
        'webhooks_allow_http' => (bool) getenv('KIPSEND_WEBHOOKS_ALLOW_HTTP'),
        // Rest between full 500-line batches while kipsend-logd catches up on a backlog, in milliseconds. 0 disables it.
        'log_batch_pause_ms' => getenv('KIPSEND_LOG_BATCH_PAUSE_MS') !== false ? max(0, (int) getenv('KIPSEND_LOG_BATCH_PAUSE_MS')) : 50,
        'retention_days' => 30, // messages and delivery events; suppressions and daily_stats are kept
        // Days an unsubscribe link keeps working after the send. Less than retention_days has no effect.
        'unsubscribe_days' => (int) (getenv('KIPSEND_UNSUBSCRIBE_DAYS') ?: App\Mail\UnsubscribeLinks::DAYS),
        'warmup_start' => 50,    // first daily cap; doubles after each healthy day that used 80 percent of it
        'warmup_max' => 20000,
        // Circuit breaker overrides (defaults in App\Ops\CircuitBreaker::DEFAULTS).
        'breaker' => [],
        // Blocklists: Spamhaus is checked only when a (free) DQS key is set.
        'spamhaus_dqs_key' => getenv('KIPSEND_SPAMHAUS_DQS_KEY') ?: '',
        'blocklist_zones' => ['b.barracudacentral.org', 'bl.spamcop.net', 'dnsbl.dronebl.org', 'psbl.surriel.com'],
        'blocklist_removal_urls' => [], // zone => page, merged over the built-in defaults
        // Reputation pulls. Each is off (the daily job says "skipped: not configured") until its keys are set.
        // Google Postmaster Tools: an OAuth client plus a refresh token with the postmaster.readonly scope.
        'gpt_client_id' => getenv('KIPSEND_GPT_CLIENT_ID') ?: '',
        'gpt_client_secret' => getenv('KIPSEND_GPT_CLIENT_SECRET') ?: '',
        'gpt_refresh_token' => getenv('KIPSEND_GPT_REFRESH_TOKEN') ?: '',
        // Microsoft SNDS: the automated data access key from the SNDS portal.
        'snds_key' => getenv('KIPSEND_SNDS_KEY') ?: '',
    ],
    'admin'   => ['enabled' => true],   // /admin CRUD panel, gate: users.is_admin = 1
    'uploads' => ['dir' => __DIR__ . '/public/uploads'],
    'base_url' => getenv('KIP_BASE_URL') ?: 'http://localhost:8080',   // absolute links in emails; also pins the OAuth redirect URI
    'mail'     => ['transport' => 'log', 'log_path' => $dataDir . '/mail.log', 'from' => 'noreply@localhost'],
    // "Sign in with a provider" (guide ch. 6). A provider's button appears on
    // the login page only while its credentials are configured AND pass the
    // readiness probe (Kip\Auth\OAuthHealth); 'probe' => false trades the live
    // check for config-only gating. The redirect URI is
    // {base_url}/oauth/callback/{provider} and must match the provider's own
    // registration exactly, so KIP_BASE_URL has to be the site's real URL.
    // Per first URL segment, non-GET only (guide ch. 6). The OAuth callback is
    // the one guest POST the kernel admits cross-site (Apple's form_post), so it
    // carries its own bucket; the state check inside is cheap, the throttle
    // keeps a flood from leaning on the session store.
    'rate_limit' => [
        'oauth' => ['max' => 20, 'window' => 60],
        // /u/{token} takes unauthenticated POSTs from mail providers; cap each address.
        'u' => ['max' => 60, 'window' => 60],
        // /events/ses takes signed SNS callbacks. SNS delivers bursts, so this is higher than 'u'.
        'events' => ['max' => 300, 'window' => 60],
    ],
    'oauth' => ['probe' => true, 'providers' => [
        'google' => [
            'client_id' => getenv('KIP_OAUTH_GOOGLE_CLIENT_ID') ?: null,
            'client_secret' => getenv('KIP_OAUTH_GOOGLE_CLIENT_SECRET') ?: null,
        ],
        'github' => [
            'client_id' => getenv('KIP_OAUTH_GITHUB_CLIENT_ID') ?: null,
            'client_secret' => getenv('KIP_OAUTH_GITHUB_CLIENT_SECRET') ?: null,
        ],
        'microsoft' => [
            'client_id' => getenv('KIP_OAUTH_MICROSOFT_CLIENT_ID') ?: null,
            'client_secret' => getenv('KIP_OAUTH_MICROSOFT_CLIENT_SECRET') ?: null,
        ],
        'discord' => [
            'client_id' => getenv('KIP_OAUTH_DISCORD_CLIENT_ID') ?: null,
            'client_secret' => getenv('KIP_OAUTH_DISCORD_CLIENT_SECRET') ?: null,
        ],
        'facebook' => [
            'client_id' => getenv('KIP_OAUTH_FACEBOOK_CLIENT_ID') ?: null,
            'client_secret' => getenv('KIP_OAUTH_FACEBOOK_CLIENT_SECRET') ?: null,
        ],
        'apple' => [
            'client_id' => getenv('KIP_OAUTH_APPLE_CLIENT_ID') ?: null,      // the Services ID
            'apple_team_id' => getenv('KIP_OAUTH_APPLE_TEAM_ID') ?: null,
            'apple_key_id' => getenv('KIP_OAUTH_APPLE_KEY_ID') ?: null,
            'apple_key_file' => getenv('KIP_OAUTH_APPLE_KEY_FILE') ?: null,  // the .p8, chmod 600
        ],
    ]],];
