# Deploying Kipsend on a Single Server

This guide takes you from "I have no server" to "my first real message was delivered and
signed". It is written for one person doing it once, carefully. Plan an afternoon for the
install and about four weeks for warm-up.

Think of the setup as running your own small post office. The post office needs a street
address that people trust (the IP address and its reverse name), a stamp that proves
letters are yours (DKIM), a published list of who may send for you (SPF), and a return box
for letters that bounce (the bounce domain). Most of this guide is getting those four
things right. The install script does the rest.

Prefer to let Amazon SES or Azure Communication Services do the sending? See [Choosing a Mail Provider](providers.md). This
guide stays the default path.

## What You Are Buying

You need a small virtual private server (VPS) with:

- Ubuntu 24.04 LTS. It is the only supported system: it ships PHP 8.3 in its own
  repository, which the app needs. The installer stops on anything else.
- 1 CPU, 2 GB RAM, 20 GB disk is plenty to start. 1 GB can run it, but it is tight:
  Postfix, OpenDKIM, Dovecot, PHP-FPM and the log reader all sit in memory together, and
  a mail burst or a package upgrade can push a 1 GB box into the out-of-memory killer, which
  picks a victim at random (often Postfix). 2 GB leaves room. If you must use 1 GB, add the
  swap file below.
- A dedicated public IPv4 address that has never sent spam.
- Outbound port 25 open. Many providers block it by default.
- The ability to set reverse DNS (a PTR record) for the address.

Ask the provider before you pay. Providers that sell "no port 25" servers cannot work.
Here is a ticket you can paste:

> Hello. I plan to run a low-volume transactional mail server on a new VPS (about 1,000
> messages a day to start, opted-in recipients, with unsubscribe links). Before I order,
> please confirm: (1) outbound TCP port 25 is open on this plan, or tell me how to have it
> opened; (2) I can set reverse DNS (PTR) for the server's IPv4 address to
> mail.example.com; (3) the IPv4 address is dedicated, and you can tell me whether it
> appears on any public blocklist. Thank you.

Port 25 is the one that bites. Many providers keep it closed on new accounts until you have
paid a first invoice or opened a support ticket, so open that ticket on day one, before you
spend an evening on DNS. Test it from the server: find the mail host of any mailbox
provider with `dig +short mx example.net`, then run `nc -vz <that host> 25`. A prompt
"succeeded" means open; a hang means blocked.

Do not buy anything until you have an answer. Nothing in this repository buys or starts
anything for you.

## Names You Need Before You Start

Pick these and write them down. The examples below use `example.com`.

- **Mail name**: `mail.example.com`. What the server calls itself. Its PTR must equal this.
- **Panel name**: `send.example.com`. Where you open the dashboard and where the API lives.
  It can be the same as the mail name.
- **Sending domain**: `example.com`. The domain in the From address.
- **Bounce domain**: `bounces.example.com`. Where bounce reports return. One per sending
  domain. The app tells Postfix about it for you (see step 7).

## DNS Records

Create these at your DNS host. Replace `203.0.113.10` with your server's IPv4 address.

| Name | Type | Value |
| --- | --- | --- |
| `mail.example.com` | A | `203.0.113.10` |
| `send.example.com` | A | `203.0.113.10` |
| `10.113.0.203.in-addr.arpa` | PTR | `mail.example.com.` (set at your VPS provider) |
| `example.com` | TXT | `v=spf1 ip4:203.0.113.10 -all` |
| `bounces.example.com` | TXT | `v=spf1 ip4:203.0.113.10 -all` |
| `bounces.example.com` | MX | `10 mail.example.com.` |
| `_dmarc.example.com` | TXT | `v=DMARC1; p=none; rua=mailto:dmarc@bounces.example.com` |
| `<selector>._domainkey.example.com` | TXT | `v=DKIM1; k=rsa; p=...` (printed by the app) |

Notes:

- The PTR is set in your provider's control panel, not at your DNS host. Check it with
  `dig -x 203.0.113.10 +short`. It must return `mail.example.com.`, and the A record must
  point back to the same address.
- The DKIM record is long. Many DNS hosts want it split in pieces of 255 characters; the
  app prints it that way. The selector defaults to `ks` plus the year and month, for
  example `ks202611`.
- Start DMARC at `p=none`. Move to `quarantine` only after weeks of clean reports.
- You can ask the app for the exact values at any time:
  `kipsend domain:check example.com`. It also gates activation: a domain cannot go live
  until DKIM, SPF, bounce SPF and the bounce MX all pass.

## DMARC Reports

Receiving providers mail a daily summary of what they saw from your domain to the `rua`
address in its `_dmarc` record. Kipsend takes these at `dmarc@` the bounce domain and
stores them. Each domain's page links to the totals per sending address.

On an existing install, first update as described under "Updates and Rollbacks". The
installer adds two PHP packages (XML and ZIP) and lets Postfix accept `dmarc@`. Then
change the `_dmarc` record to `rua=mailto:dmarc@bounces.example.com`. In the other order,
reports sent before the update are refused.

If the bounce domain is not the sending domain or a name under it, the bounce domain must
also publish that it takes the reports (RFC 7489 section 7.1). For `example.com` with the
bounce domain `bounces.mailer.example`:

| Name | Type | Value |
| --- | --- | --- |
| `example.com._report._dmarc.bounces.mailer.example` | TXT | `v=DMARC1` |

With Amazon SES or Azure Communication Services, keep `rua=mailto:postmaster@example.com`:
this server does not take mail for the bounce domain there, so the app does not collect
reports.

Reports are unauthenticated mail: anyone can send one that names your domain. Each domain
accepts at most 50 reports and 20,000 report rows a day, and anyone can use up that budget.
Until it frees up, the server still accepts genuine reports and then discards them. Treat the
figures as hints.

## Install

1. Build a release on your own machine and copy it to the server. The server never needs
   Composer, Packagist or git credentials: the PHP libraries (the Kip framework and the
   rest) travel inside the tarball.

   ```
   deploy/bin/build-release                 # on your machine; writes build/kipsend-<version>.tar.gz
   scp build/kipsend-*.tar.gz you@mail.example.com:
   ```

   The builder copies only the app's own folders and files, so anything else you keep at the
   top of your checkout stays behind. It also leaves out `research/`, `docs/superpowers/`,
   `tests/`, databases, `node_modules/` and your `deploy/env`. It runs
   `composer install --no-dev --optimize-autoloader` on the copy and packs it with
   `vendor/` included. It needs PHP 8.3, Composer, rsync and tar on your machine, and
   network access for Composer to fetch the framework (free). Then on the server, as root:

   ```
   mkdir kipsend && tar -xzf kipsend-*.tar.gz -C kipsend && cd kipsend
   ```
2. Prepare the settings file:

   ```
   cp deploy/env.example deploy/env
   chmod 600 deploy/env
   openssl rand -hex 32        # paste the result as KIPSEND_SECRET
   nano deploy/env
   ```

   Fill in the host names, the server IP, `KIPSEND_SECRET`, and `KIPSEND_ALERT_EMAIL`
   (use an address on a different provider than this server, or alerts die with it).
   Leave `KIP_TRUSTED_PROXY` and `KIPSEND_WEBHOOKS_ALLOW_HTTP` commented out. The app turns
   them on for any text at all, even "0".
3. Read `deploy/install.sh`. Then run it. It refuses to run unless you confirm:

   ```
   sudo KIPSEND_CONFIRM=yes ./deploy/install.sh
   ```

   It installs packages, creates the `kipsend` user and folders, copies the app and its
   libraries to `/opt/kipsend`, writes the configs, and runs the database migrations. It
   starts nothing. Running it again is safe; changed files are saved next to the originals
   with a `.kipsend-bak-` suffix first. Anything you added to `/etc/postfix/main.cf` by hand
   is replaced, except the SES relay settings while `KIPSEND_PROVIDER` is `ses`, and the
   script says when it removes a `relayhost`. If you would rather keep the tarball packed, run
   any copy of `install.sh` with `--release /path/to/kipsend-<version>.tar.gz` and it
   unpacks the tarball itself. It refuses a `vendor/` folder that holds development
   packages, and stops on any system other than Ubuntu 24.04.
   Open the firewall now (see "Firewall" below) before you start anything.
4. Wait for the DNS records to spread, then get a certificate. Start only the web server:

   ```
   systemctl start nginx
   certbot certonly --webroot -w /var/www/certbot --cert-name kipsend \
       -d send.example.com -d mail.example.com --email you@example.net --agree-tos
   ```

   Let's Encrypt is free. Renewal is automatic. Run `install.sh` once more so nginx gets
   the full HTTPS site.
5. Create a login for the site that will send through port 587 (only needed if an older
   site sends by SMTP instead of the API):

   ```
   kipsend-smtp-user add legacy-site
   ```

   The login sends only as a domain you add and switch on in the next step. A test sent
   before that is refused.
6. Create your first domain and key, following the app's own help (`kipsend domain:add`,
   `kipsend key:create`, `kipsend dkim:generate`). Publish the DNS it prints. Run `kipsend`
   as root: it switches to the app's user and loads `/etc/kipsend/env`. Do not run
   `/opt/kipsend/bin/kipsend` by hand, which would start a second, empty set of databases.
   Check the domain, then let it send:

   ```
   kipsend domain:check example.com
   kipsend domain:activate example.com
   ```

   `domain:activate` also switches the domain's new key on and hands it to the signer,
   which reloads by itself. It refuses a domain that has no key, which would send unsigned.
   Publish the key's DNS record first: a signature nobody can look up counts as no
   signature. A domain whose checks all pass turns active without the second command. To
   rotate a key later, use the domain's page in the dashboard.
7. Publish the bounce domain's MX and SPF records (see the table above). Nothing else is
   needed on the server: the app lists the bounce domain when you add the domain (and again
   each hour), and the root helper hands the list to Postfix. Check with
   `postmap -q bounces.example.com /etc/postfix/bounce_domains`.
8. Turn everything on, then check:

   ```
   sudo KIPSEND_CONFIRM=yes ./deploy/install.sh --start
   sudo ./deploy/verify.sh
   sudo ./deploy/verify.sh --send-test hello@example.com
   ```

   `--start` refuses to run without a certificate. The test message is addressed to root,
   so it goes to your alert address when one is set. The check reads the mail log to
   confirm the message was signed. With SES or ACS the provider does the signing, so an
   unsigned message is only a warning there. A line starting FAIL tells you what to fix.
9. Make your login for the dashboard. It asks for a password without showing it:

   ```
   kipsend user:create you@example.com --admin
   ```

   The password needs 15 characters or more and must not be easy to guess. Then sign in at
   `https://send.example.com`.

## MTA-STS (Optional)

MTA-STS (RFC 8461) tells other mail servers to deliver to your bounce domain only over TLS
with a certificate that matches your mail name. It covers mail coming in to this server:
bounces, unsubscribe mail and DMARC reports. It does not change how your own mail goes
out. It works only when this server receives that mail itself, not with Amazon SES or Azure
Communication Services. It is off by default. The certificate is free.

Finish the install first, so that the full HTTPS site and the mail server's certificate are
in place. Then, for each bounce domain:

1. Publish the address of the policy host:

   | Name | Type | Value |
   | --- | --- | --- |
   | `mta-sts.bounces.example.com` | A | `203.0.113.10` |

2. In `deploy/env` set `KIPSEND_MTA_STS=on` and `KIPSEND_MTA_STS_MODE=testing`, then run
   `install.sh`. With no certificate yet, it prints a warning with the command for it.
3. Get the certificate. One certificate covers every `mta-sts.<bounce domain>` name, so
   list them all, each with its own `-d`:

   ```
   certbot certonly --webroot -w /var/www/certbot --cert-name kipsend-mta-sts \
       -d mta-sts.bounces.example.com --email you@example.net --agree-tos
   ```

4. Run `install.sh` again. It now enables the policy site. Check it:

   ```
   curl https://mta-sts.bounces.example.com/.well-known/mta-sts.txt
   sudo ./deploy/verify.sh
   ```

5. Last, publish the `_mta-sts.bounces.example.com` TXT record that
   `kipsend domain:check example.com` (or the domain's page) shows. Senders start looking
   for the policy once that record exists.

**Adding a sending domain** means reissuing the certificate: publish the new `mta-sts` A
record, run the command in step 3 again with every name, old and new, then do steps 4 and 5
for the new domain. `verify.sh` fails for a bounce domain the certificate does not name.

**Removing a domain** (you no longer point its `mta-sts` name at this server) also means
reissuing the certificate, with the remaining names only. Renewal checks every name on the
shared certificate, so one that no longer answers can make it fail for all of them.

**Start in `testing`.** Senders that find a problem still deliver. Without TLS reporting
(RFC 8460), which is not set up here, testing mode sends you no reports, so your evidence is
`verify.sh`: it fetches each policy and checks that port 25 offers a certificate for the
mail name. Run it over a week. If it stays clean, confirm that `kipsend domain:check` passes
`bounce_mx` and `mta_sts` for every sending domain, then set `KIPSEND_MTA_STS_MODE=enforce`,
run `install.sh`, and update each `_mta-sts` record with the new `id` that `domain:check`
shows. From then on, a broken or expired certificate on port 25 stops mail to the bounce
domain from senders that honor the policy.

**Before you change the mail name (`KIPSEND_HELO_NAME`), a bounce domain's MX or your
provider** (a move to Amazon SES or Azure included), withdraw MTA-STS first. Senders that
hold the old `enforce` policy refuse to deliver to a server that no longer matches it, for up
to `max_age`.

**Withdrawing it** takes three steps, because senders cache the policy for up to `max_age`
(one week when enforced, one day otherwise). Turning it straight off leaves them holding the
old one.

1. Set `KIPSEND_MTA_STS_MODE=none`, run `install.sh`, and update the `id` in each
   `_mta-sts` record.
2. Wait longer than the old `max_age`: more than a week after `enforce`.
3. Remove the `_mta-sts` records, set `KIPSEND_MTA_STS=off` and run `install.sh`. It
   disables the policy site. Then remove the `mta-sts` A records and run
   `certbot delete --cert-name kipsend-mta-sts`, so renewal does not keep trying.

## Firewall

Postfix listens on every interface (`inet_interfaces = all`) because port 25 must be public:
the bounce MX points at this server, and bounce reports, unsubscribe mail and DMARC reports
arrive there. It does not relay for strangers. `mynetworks` is loopback only, and only the
bounce, unsubscribe and `dmarc@` addresses are accepted from outside. The firewall is the second lock:
allow these five inbound ports and nothing else. Run this before `--start`, and add 22
first so you do not lock yourself out:

```
ufw allow 22/tcp     # SSH
ufw allow 25/tcp     # bounces, unsubscribe mail and DMARC reports from other mail servers
ufw allow 80/tcp     # certificate issuing and redirect to HTTPS
ufw allow 443/tcp    # the panel and the API
ufw allow 587/tcp    # the legacy site's login (remove it if nothing sends by SMTP)
ufw default deny incoming
ufw enable
```

Do the same in the provider's own firewall if it has one. Outbound traffic stays open.
`verify.sh` warns when ufw is off or allows anything else.

## Warm-Up

A brand-new address has no reputation. Mailbox providers watch it closely. Start small.

- The app caps daily sending on its own. It starts at 50 and doubles after each healthy day
  that used 80 percent of the cap. See it with `kipsend warmup:status`.
- Send only to people who asked for the mail. Start with your own addresses at each big
  provider (Gmail, Outlook, Yahoo) and reply to them, so they are marked as wanted.
- A first-week routine: day one, 20 messages to people you know. Look at each inbox and the
  spam folder. If anything lands in spam, stop and look at the headers before sending more.
- Never import a purchased or old list. A few bounces or complaints in week one can burn
  the address for months.
- If the app pauses a domain or key, it is protecting you. Find out why before running
  `kipsend resume`.

## First-Send Checklist

- [ ] `kipsend domain:check` passes for the domain, `kipsend server:check` passes.
- [ ] `dig -x <ip> +short` returns the mail name. The A record returns the same IP.
- [ ] `verify.sh` prints no FAIL.
- [ ] A test to a personal inbox shows `dkim=pass`, `spf=pass`, `dmarc=pass` in "Show original".
- [ ] The message has a visible unsubscribe link and a working `List-Unsubscribe` header.
- [ ] `kipsend blocklist:check` shows the address clear.
- [ ] Alerts reach you: temporarily set a wrong value and confirm an alert arrives, or run
      the daily task by hand.
- [ ] The daily cap is on (`kipsend warmup:status`).

## Backups

Three things matter: the databases, the DKIM private keys, and the env file. Without the
keys you must publish new DNS records; without the databases you lose history and
suppressions (and could mail people who unsubscribed, which is the worst failure).

Copy a consistent snapshot of each database. Never copy a live SQLite file with plain `cp`.

```
sudo -u kipsend sqlite3 /var/lib/kipsend/data.sqlite ".backup '/var/backups/kipsend/data.sqlite'"
```

Repeat for every `.sqlite` file in `/var/lib/kipsend` (list them with `ls /var/lib/kipsend`).
Also copy `/var/lib/kipsend/dkim` and `/etc/kipsend/env`.

The SQLite files in `/var/lib/kipsend` must be mode 0600 and owned by `kipsend`; `install.sh` sets this on every run, so check with `ls -l /var/lib/kipsend` after copying anything in by hand.

Then push the folder to another machine, nightly, with a restricted key:

```
rsync -a --delete /var/backups/kipsend/ backup@other-host:kipsend/
```

Put both steps in a script and run it from a timer. A free way is a root crontab line
(`sudo crontab -e`) that runs a script holding the commands above at 03:15 every night:

```
15 3 * * * /usr/local/sbin/kipsend-backup
```

Keep a few days of copies, not only the latest, so one bad night does not overwrite your
only good snapshot. Test a restore once, on a spare
machine, before you need it. Encrypt the copy or keep it somewhere only you can read: the
folder holds your private signing keys and secrets.

## Updates and Rollbacks

Update:

```
deploy/bin/build-release                   # on your machine
scp build/kipsend-*.tar.gz you@mail.example.com:
sudo KIPSEND_CONFIRM=yes ./install.sh --release ~/kipsend-<version>.tar.gz   # any copy of install.sh
```

Build a new release on your machine, copy it over, unpack it and run the script from
inside it (or pass `--release`). The update keeps the settings in `/etc/kipsend/env`. To
change them, put a `deploy/env` in the unpacked release or name a file in
`KIPSEND_ENV_FILE`. The script copies the new code and libraries over
`/opt/kipsend`, writes the configs and runs the database migrations. Services that were
enabled stay enabled. If they were running, it then checks the nginx config, reloads nginx
and Postfix, and restarts PHP-FPM, `kipsend-logd` and `kipsend-webhooks`, so there is
nothing to restart by hand for those. It starts nothing that was stopped.

If an earlier release left `/etc/resolv.conf` on the `systemd-resolved` stub, the update
points it at Unbound, so `server:check` reads published DNS and not the server's own name.

It does not restart OpenDKIM, Dovecot, Unbound or fail2ban, although it rewrites their
config files. After a release that changes their settings, restart those by hand:

```
systemctl restart opendkim dovecot unbound fail2ban
```

Port 587 sends only as your own domains. Before you update a server where a site sends by
SMTP, open Domains in the dashboard and check that the domain it sends as is Active. Where
this server signs its own mail, that domain also needs an active DKIM key, listed on the
domain's page. If either is missing, its mail is refused after the update.

Unsubscribe records are now removed 30 days after the send. Some earlier builds kept them a
year. If yours did, and you have sent mail with `unsubscribe: true`, add
`KIPSEND_UNSUBSCRIBE_DAYS=365` to `/etc/kipsend/env` (or to the env file you pass to the
update) before you update. Without it the daily task removes the older records, and their
links stop working.

Before any update, take a backup (above). Migrations only move forward. To roll back, stop
the services, restore the databases from the backup, and install the previous release
tarball again with `--start`: without it the stopped services stay stopped.

## Swap File (1 GB Servers)

Swap is disk used as slow extra memory. It will not make a small server fast, but it turns
a sudden kill into a short slowdown. Create 1 GB:

```
sudo fallocate -l 1G /swapfile
sudo chmod 600 /swapfile
sudo mkswap /swapfile
sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
echo 'vm.swappiness=10' | sudo tee /etc/sysctl.d/99-swap.conf
sudo sysctl --system
```

Check with `free -h`. Skip this on 2 GB unless you see memory kills in `dmesg`.

## How Long Unsubscribe Links Work

Each message sent with `unsubscribe: true` leaves one small record, the recipient's address
and your domain, so that its unsubscribe link can be answered. The daily task removes the
record after 30 days. To keep links working longer, add `KIPSEND_UNSUBSCRIBE_DAYS` to your
env file (365 keeps them a year) and run `install.sh` again. A value under `retention_days`
(30) changes nothing, because a link also works while its message is in the history.

The days are counted from the send call. A message the mail queue retries for days reaches
the reader later than that, so raise the number if you want 30 full days from delivery.

At 20,000 such messages a day, the default warm-up ceiling, the records take about 110 MB
at 30 days and about 1.3 GB at 365, so plan disk for them.

## The Database File Does Not Shrink

When old rows are deleted (see `retention_days`), SQLite keeps the freed space inside the
file for reuse. The file stays the same size, which is normal and harmless: it will not
grow again until that free space is used up.

Kipsend does part of the job by itself. Every Sunday the daily task empties the
write-ahead log file (`wal_checkpoint(TRUNCATE)`), skips databases under 64 MB, and takes
the write lock the same way the rest of the app does, so it never blocks sending. It shows
up as `database_maintenance` in the cron log.

Giving space back to the system needs one more step that Kipsend does not do for you.
SQLite only shrinks a file that was switched to incremental mode, and no database starts in
that mode. Until you switch it, the Sunday job logs "auto_vacuum is off" and leaves the
main file alone. Do the switch once per database. Stop the services and timers first, so
nothing waits on the lock:

```
sudo systemctl stop kipsend-cron-hourly.timer kipsend-cron-sixhourly.timer kipsend-cron-daily.timer
sudo systemctl stop php8.3-fpm kipsend-webhooks kipsend-logd
sudo -u kipsend sqlite3 /var/lib/kipsend/data.sqlite 'PRAGMA auto_vacuum=INCREMENTAL; VACUUM;'
sudo systemctl start php8.3-fpm kipsend-webhooks kipsend-logd
sudo systemctl start kipsend-cron-hourly.timer kipsend-cron-sixhourly.timer kipsend-cron-daily.timer
```

A full `VACUUM` rewrites the whole file, so it needs free disk equal to the database size
and locks everyone out while it runs. Do it by hand in a quiet hour, never from a timer.

## Log Rotation

`deploy/logrotate/kipsend` rotates the app's logs in `/var/log/kipsend` and the panel's own
mail file in the data folder. The system rotates `/var/log/mail.log`. Leave its naming
alone: the log reader looks for the rotated file as `mail.log.1`, so keep the default
numbering and keep `delaycompress`.

To keep the logs from filling a small disk, `weekly` plus `rotate 8` keeps about two months
of the app's logs. Shorten `rotate` if the disk is under 20 GB.

Note that `config.php` sends the panel's own mail (such as password resets) to a log file
instead of delivering it, until you change the mail transport. Do not expect those emails
to arrive.

## Monitoring

The cron tasks do the watching. They check blocklists, the circuit breaker, DNS records,
and server health, and they send a daily digest. Alerts go to `KIPSEND_ALERT_EMAIL` and to
`KIPSEND_ALERT_WEBHOOK_URL` if you set one. A phone push service that accepts a plain-text
POST works well, because it does not depend on your mail server being up.

The alert POST refuses addresses that point inside your own network (private ranges,
loopback, plain `http`), the same guard the webhook sender uses. If your alert receiver
really lives on a private address, set `KIPSEND_ALERT_ALLOW_INTERNAL=1` in the env file.
Leave it unset when the receiver is on the public internet.

Also look at these yourself in the first weeks:

- `mailq` should be empty or near empty. A growing queue means a provider is deferring you.
- `systemctl status kipsend-logd kipsend-webhooks`.
- `tail -f /var/log/mail.log`.
- `fail2ban-client status kipsend-submission`.

## Postmaster Tools

These free dashboards show how the big providers see you. Sign up once the domain has real
volume.

- **Google Postmaster Tools** (postmaster.google.com): add the sending domain and verify it
  with the TXT record Google gives you. Data appears after a few hundred messages a day.
  The app can read it through the API if you set `KIPSEND_GPT_*` values (optional).
- **Microsoft SNDS and JMRP** (sendersupport.olc.protection.outlook.com/snds): register
  the server IP. SNDS shows what Outlook sees; JMRP forwards spam complaints. The data key
  goes in `KIPSEND_SNDS_KEY` (optional).
- **Yahoo Sender Hub** (senders.yahooinc.com): register the domain for the complaint feedback
  loop. Yahoo requires a working one-click unsubscribe.

## Troubleshooting

**The queue is growing.** Run `postqueue -p | head`. The reason sits in brackets. "Connection
timed out" on port 25 means the provider blocks outbound mail. A 4xx deferral from one
provider means you are being slowed; the app's throttle handles that, give it a few hours.

**Mail lands in spam.** Open the message headers. Check `dkim`, `spf` and `dmarc` results.
Then check `kipsend blocklist:check`, and that the PTR matches the mail name.

**`opendkim` cannot read a key.** The signer runs as `kipsend`, so the key must be owned
by `kipsend` with mode 0600, in a 0700 folder: `ls -l /var/lib/kipsend/dkim`. Check
`systemctl show -p User opendkim` prints `kipsend` (the drop-in is
`/etc/systemd/system/opendkim.service.d/kipsend.conf`). Then
`opendkim-testkey -d example.com -s <selector> -x /etc/opendkim.conf`.

**Mail is stuck with "milter" errors.** The signer is down, or Postfix cannot open its
socket: `ls -l /run/opendkim/opendkim.sock` should show `kipsend postfix` and `srw-rw----`.
Postfix defers mail on purpose instead of sending it unsigned. `systemctl restart opendkim`;
the queue then flushes itself.

**`server:check` says the resolver is blocked.** The blocklists refuse lookups from big
shared resolvers. Make sure the server uses its own Unbound (`cat /etc/resolv.conf` shows
`127.0.0.1`).

**Bounces never register.** Check the bounce domain is in the app's list
(`cat /var/lib/kipsend/postfix/kipsend-bounce-domains`, written hourly) and that
`postmap -q bounces.example.com /etc/postfix/bounce_domains` prints a line. If the list
has it but the map does not, run `/usr/local/libexec/kipsend/apply` and read what it says.
Then send a message to `bounce+msg_000000000000000000000000@bounces.example.com` and look
in `/var/log/mail.log`.

**Messages show "failed: never_handed_off" but the mail arrived.** Kipsend marks a message
failed if it is still queued 14 hours after it was accepted and the log tailer, having read
that far, found no delivery event. While the tailer is down, messages stay `queued`. If the
delivery lines never reached `/var/log/mail.log`, or were rotated away before being read,
mail Postfix delivered can still look unsent. Check the logs for the recipient before
pressing Retry, because Retry sends the message again.

**Login on port 587 fails.** `doveadm auth test NAME` checks the password file. The Dovecot
socket at `/var/spool/postfix/private/auth` must exist.

**Port 587 says "This server sends only as the domains added in Kipsend".** The envelope
sender and the `From` header must each be at a domain that is added and active, and, when
this server signs its own mail, has an active key. Domains in the dashboard shows which
domains are active, and each domain's page lists its keys. A change reaches Postfix within
seconds. To rebuild the tables by hand, run `kipsend senders:sync`, then
`systemctl start kipsend-apply`, and read `/etc/postfix/kipsend-senders`.

## Known Gaps

Say these out loud to yourself before relying on the setup:

- The installer and `verify.sh` were run on a throwaway Ubuntu 24.04 machine with no public
  address. Certificates, public DNS and delivery to real mailbox providers were not tried.
  Treat your first install as a rehearsal: use a throwaway server, read each failure, and
  fix the template.
- The mail host's own name takes no mail. Only the bounce domains do on port 25, so
  `postmaster@` and `abuse@` at `mail.example.com` are refused with "Relay access denied".
  Publish those addresses on a domain whose mail you read.
