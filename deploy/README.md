# Deploy Folder Index

Everything needed to put Kipsend on one Ubuntu 24.04 LTS server. The guide for
humans is [docs/deploy.md](../docs/deploy.md). Read it first. These files are what it uses.

Nothing here runs by itself. `install.sh` copies and fills in the templates, and starts
nothing until you pass `--start`.

| Path | What it is |
| --- | --- |
| `install.sh` | Installs packages, writes every config, runs migrations. `--start` turns services on. `--release FILE` installs from a release tarball. |
| `verify.sh` | Read-only checks after install: ports, Postfix settings, signing keys, queue, web. |
| `env.example` | Every setting the app reads, plus a few that only `install.sh` reads. |
| `postfix/` | `main.cf`, `master.cf`, header cleanup, bounce routing maps. |
| `opendkim/` | Signer config and trusted hosts. The systemd drop-in that runs it as `kipsend` is `systemd/opendkim-kipsend.conf`. |
| `dovecot/` | Login-only config for port 587, and `kipsend-smtp-user` to manage logins. |
| `unbound/` | Local resolver, so blocklist lookups and DNSSEC checks work. |
| `nginx/` | Site files (bootstrap for port 80, full HTTPS, the optional MTA-STS policy host) and the PHP snippet. |
| `php-fpm/` | The PHP pool. |
| `systemd/` | Cron timers, log reader, webhook sender, and the root helper units. |
| `bin/` | Small helper programs: release builder (runs on your machine), bounce wrapper, root helper, certbot hook. |
| `logrotate/`, `fail2ban/` | Sample log rotation and a ban rule for the submission port. |

## Where Things Land on the Server

| Thing | Location |
| --- | --- |
| Application code (read-only to the app) | `/opt/kipsend` |
| Settings file | `/etc/kipsend/env` |
| Databases, DKIM keys (folder 0700, keys 0600, owner `kipsend`), generated Postfix files | `/var/lib/kipsend` |
| Signer socket (owner `kipsend`, group `postfix`, closed to others) | `/run/opendkim/opendkim.sock` |
| App logs | `/var/log/kipsend` |
| Helpers | `/usr/local/libexec/kipsend`, `/usr/local/sbin/kipsend`, `/usr/local/sbin/kipsend-smtp-user` |
| Certificates | `/etc/letsencrypt/live/kipsend/`, plus `kipsend-mta-sts/` when MTA-STS is on |

## How the App Talks to Postfix and OpenDKIM

The app runs as the unprivileged `kipsend` user. It writes files and never edits `/etc` or
reloads a service. A small root helper (`/usr/local/libexec/kipsend/apply`, started by
`kipsend-apply.path` and an hourly timer) does that part. It checks each line of the app's
files against a strict pattern before using it, then:

- loads provider throttle settings into Postfix and rebuilds the routing map,
- rebuilds the do-not-send map Postfix checks on port 587,
- builds the two tables that hold port 587 to your own domains, from the app's list of them,
- rebuilds the bounce domain map from the app's list and reloads Postfix when it changes,
- reloads the signer when the DKIM key tables change.

### The signer runs as the app user

OpenDKIM runs as `kipsend`, the same user that owns the private keys. A systemd drop-in
(`opendkim-kipsend.conf`) sets `User=kipsend` and `Group=postfix`. The keys stay 0600 in a
0700 folder, so no one else can read them, there are no file ACLs to maintain, and
OpenDKIM's own key safety check (`RequireSafeKeys`) stays on.

Postfix reaches the signer over a unix socket, `/run/opendkim/opendkim.sock`. systemd
creates `/run/opendkim` at each start as `kipsend:postfix`, mode 0750, and the signer's
`UMask 007` closes the socket to others (mode 0770). Because the group is `postfix`, Postfix (which runs as
the `postfix` user) can open it and nobody else can. The other common way is to add the
`postfix` user to the signer's group. Setting the signer's group to `postfix` does the same
job without changing any user's groups.

### Port 587 sends only as your domains

The app writes the domains that may send to `/var/lib/kipsend/postfix/kipsend-sender-domains`
whenever one is switched on or off, and again each hour. The helper checks each line, then
writes `/etc/postfix/kipsend-senders` (the envelope sender, checked by the submission
service) and `/etc/postfix/kipsend-from` (the `From` header, checked by
`submission-cleanup` in `master.cf`). Both are `regexp` tables: no `postmap` needed. With no
domain listed, port 587 refuses every sender.

### Bounce domains are automatic

Each sending domain has a bounce domain. The app's hourly job writes all of them, one per
line, to `/var/lib/kipsend/postfix/kipsend-bounce-domains` (only well-formed host names).
The helper checks each line again, rebuilds `/etc/postfix/bounce_domains`, runs `postmap`
and reloads Postfix. After `kipsend domain:add`, the new bounce domain is accepted within
the hour, or at once with `systemctl start kipsend-cron@hourly`. Its MX record is still
yours to publish. `KIPSEND_BOUNCE_DOMAINS` in the env file is an optional first-install seed.

### Getting the code onto the server

The framework package is downloaded by Composer, and the server never does that. On your
own machine, `deploy/bin/build-release` installs the production libraries into a copy of
the app and packs everything, `vendor/` included, into `build/kipsend-<version>.tar.gz`.
The server only needs that file. See [docs/deploy.md](../docs/deploy.md).
