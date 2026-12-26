# Kipsend

Kipsend is a self-hosted sender for transactional email: order receipts, password resets, sign-in codes. You run it on your own server. Your apps send mail through a small JSON API, and Postfix delivers it, signed with your domain's DKIM key. Amazon SES or Azure Communication Services can do the sending instead; see [docs/providers.md](docs/providers.md).

It is for operators who want to own their sending reputation and see exactly what happened to every message.

## What it does

- **Sends through an API.** `POST /v1/send` takes a message and queues one copy per recipient. See [docs/api.md](docs/api.md).
- **Tracks every outcome.** It reads the Postfix log and records delivered, deferred, bounced and expired, with the receiving server's own reply.
- **Keeps a do-not-send list.** Hard bounces, complaints and one-click unsubscribes add an address to the list. Listed addresses are skipped at the API and again by Postfix.
- **Protects your reputation.** Per-key daily limits, a per-address hourly cap, IP warm-up limits, slow lanes for big providers that say "slow down", and an automatic pause when bounce or complaint rates climb.
- **Checks your setup.** Dashboard checks for SPF, DKIM, DMARC, reverse DNS and public blocklists, with alerts when something changes.
- **Reports outcomes by webhook.** Signed events for delivered, bounced, suppressed and more. See [docs/webhooks.md](docs/webhooks.md).
- **Rates your wording.** An optional content check warns about, or blocks, copy that reads like spam. See [docs/content-scoring.md](docs/content-scoring.md).
- **Gives you a dashboard.** Overview, messages, suppressions, API keys, domains, webhooks and settings. Admins only. It works with scripting turned off.

## What you need

A server with a clean public IP address, port 25 open both ways, and DNS you control. Kipsend is built for a small Ubuntu 24.04 LTS server. The app itself needs PHP 8.3 or newer with the SQLite, curl, mbstring, DOM, zip and zlib extensions; the installer adds them.

## Put it on a server

Follow [docs/deploy.md](docs/deploy.md). It covers buying the server, DNS, installing, warming up the IP and a go-live checklist. If your mail starts landing in spam or a provider blocks you, use [docs/blocklist-runbook.md](docs/blocklist-runbook.md).

## Try it on your own machine

This runs the app and the dashboard with a stand-in for sendmail, so nothing is delivered. It needs PHP 8.3 or newer.

```bash
composer install
export KIPSEND_SENDMAIL="$PWD/bin/fake-sendmail"     # saves each message as a file in ./spool
export KIPSEND_SECRET="$(openssl rand -hex 32)"       # lets "unsubscribe": true work
export KIPSEND_SKIP_RECIPIENT_DNS=1                   # DEV ONLY: skip the recipient DNS check so this works offline. Never set on a server.

php bin/kipsend domain:add example.test
php bin/kipsend dkim:generate example.test           # a domain needs a signing key before it can send
php bin/kipsend domain:activate example.test
php bin/kipsend key:create "local test" example.test   # prints the key once
php bin/kip user:create you@example.test 'a-long-password' --admin   # 15 characters or more, not a repeat or a keyboard run
php bin/kip serve                                      # always http://localhost:8080 (it ignores --port)
```

Log in at `http://localhost:8080/auth/login`, then send a message:

```bash
curl -sS http://localhost:8080/v1/send \
  -H "Authorization: Bearer ks_..." \
  -H "Content-Type: application/json" \
  -d '{"from":"hi@example.test","to":"you@example.net","subject":"Hello","text":"It works."}'
```

The message appears in the dashboard and as a file under `spool/`. Delivery outcomes, bounces and the real DNS checks need a real server.

## Run the tests

```bash
php -d memory_limit=1G vendor/bin/phpunit
```

## Daily operator commands

`php bin/kipsend` runs these: `domain:add`, `domain:activate`, `domain:check`, `key:create`, `dkim:generate`, `dkim:activate`, `dkim:write-config`, `server:check`, `suppress:sync`, `resume domain|key <name>`, `warmup:status`, and `blocklist:status`. Key names are unique among live keys, so `resume key <name>` always means one key.

## Documents

| Read this | When you want to |
| --- | --- |
| [docs/deploy.md](docs/deploy.md) | set up a server from nothing |
| [docs/api.md](docs/api.md) | send mail or read back a message's status |
| [docs/integration.md](docs/integration.md) | send from an old PHP app over SMTP, a Kip app, or curl, with unsubscribe links |
| [docs/agent-prompt.md](docs/agent-prompt.md) | have a coding assistant wire your app to Kipsend |
| [docs/webhooks.md](docs/webhooks.md) | get delivery events pushed to your app |
| [docs/content-scoring.md](docs/content-scoring.md) | turn on the wording check |
| [docs/blocklist-runbook.md](docs/blocklist-runbook.md) | handle a blocklist listing or a reputation drop |

## License

MIT.
