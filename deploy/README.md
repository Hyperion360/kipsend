# Deploy Folder Index

Everything needed to put Kipsend on one Debian 12 or Ubuntu 24.04 server. The guide for
humans is [docs/deploy.md](../docs/deploy.md). Read it first. These files are what it uses.

Nothing here runs by itself. `install.sh` copies and fills in the templates, and starts
nothing until you pass `--start`.

| Path | What it is |
| --- | --- |
| `install.sh` | Installs packages, writes every config, runs migrations. `--start` turns services on. |
| `verify.sh` | Read-only checks after install: ports, Postfix settings, signing keys, queue, web. |
| `env.example` | Every setting the app reads, plus a few that only `install.sh` reads. |
| `postfix/` | `main.cf`, `master.cf`, header cleanup, bounce routing maps. |
| `opendkim/` | Signer config and trusted hosts. |
| `dovecot/` | Login-only config for port 587, and `kipsend-smtp-user` to manage logins. |
| `unbound/` | Local resolver, so blocklist lookups and DNSSEC checks work. |
| `nginx/` | Site files (bootstrap for port 80, full HTTPS) and the PHP snippet. |
| `php-fpm/` | The PHP pool. |
| `systemd/` | Cron timers, log reader, webhook sender, and the root helper units. |
| `bin/` | Small helper programs: bounce wrapper, root helper, certbot hook. |
| `logrotate/`, `fail2ban/` | Sample log rotation and a ban rule for the submission port. |

## Where Things Land on the Server

| Thing | Location |
| --- | --- |
| Application code (read-only to the app) | `/opt/kipsend` |
| Settings file | `/etc/kipsend/env` |
| Databases, DKIM keys, generated Postfix files | `/var/lib/kipsend` |
| App logs | `/var/log/kipsend` |
| Helpers | `/usr/local/libexec/kipsend`, `/usr/local/sbin/kipsend-smtp-user` |
| Certificates | `/etc/letsencrypt/live/kipsend/` |

## How the App Talks to Postfix and OpenDKIM

The app runs as the unprivileged `kipsend` user. It writes files and never edits `/etc` or
reloads a service. A small root helper (`/usr/local/libexec/kipsend/apply`, started by
`kipsend-apply.path` and an hourly timer) does that part. It checks each line of the app's
files against a strict pattern before using it, then:

- loads provider throttle settings into Postfix and rebuilds the routing map,
- rebuilds the do-not-send map Postfix checks on port 587,
- lets the signer read new DKIM keys and reloads it when the key tables change.

Bounce domains are the one thing you add by hand: each sending domain's bounce domain
must be listed in `KIPSEND_BOUNCE_DOMAINS` in the env file, then run `install.sh` again.
