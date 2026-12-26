# Choosing a Mail Provider

Kipsend can send mail three ways. You pick one with a single setting, and you can switch
back at any time.

## Choosing a Mode

**Postfix-only** is the default, and it is fully supported. Postfix on your own server
delivers straight to each recipient. You publish your own SPF, reverse DNS and DKIM
records and warm up your own IP address. The [deploy guide](deploy.md) covers all of it.
Nothing in this document changes that path. If you never set `KIPSEND_PROVIDER`, you are
in this mode.

**Amazon SES relay** hands each message to Amazon Simple Email Service. Postfix still
accepts the message from Kipsend, but instead of delivering it, Postfix passes it to SES.
Amazon signs the mail, sends it from its own addresses, and reports back what happened
(delivered, bounced, complained about). Think of it as keeping your own mailroom but
giving the outgoing letters to a courier who already has a good reputation.

**Azure Communication Services (ACS)** hands each message to Microsoft's email service
over its REST API. Postfix delivers nothing outbound in this mode; Kipsend signs the
request with your resource key, Azure sends from your verified domain, and Azure Event
Grid reports what happened to an endpoint on this server. Bounces come back through those
reports, not as mail to this server, and unsubscribes arrive only over HTTPS.

SES bills per message. ACS bills per email and per Event Grid operation; check
Microsoft's current pricing before you switch. Kipsend adds no cost of its own. Note the
sending limits a new Azure subscription starts with: 30 emails a minute and 100 an hour,
at most 50 recipients per message, and at most 10 MB per request. Check Amazon's current
pricing too, and note that new SES accounts start in a sandbox with strict limits until
you ask for production access.

## Setting Up Amazon SES

Two commands create most of what relay mode needs, in the region you will send from (for
example `us-east-1`). Add your domains in Kipsend, give each a DKIM key and activate them
first. Put AWS credentials in your
shell as `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY` (plus `AWS_SESSION_TOKEN` for
temporary ones), then run this on the server:

```bash
sudo --preserve-env=AWS_ACCESS_KEY_ID,AWS_SECRET_ACCESS_KEY,AWS_SESSION_TOKEN runuser -u kipsend -- bash -c "set -a; . /etc/kipsend/env; set +a; cd /opt/kipsend && php bin/kipsend ses:setup us-east-1"
```

`ses:setup` creates the SNS topic (`--topic=`, default `kipsend-events`), lets SES publish
to it, creates the configuration set (`--config-set=`, default `kipsend`) with its event
destination, and adds every active domain to SES. It prints the lines to add to
`deploy/env` and the DKIM records to publish. Running it again is safe: it keeps any
statement you added to the topic policy and shows the DKIM records again. An event
destination that already exists is NOT changed, and the command says so. When it does,
check in SES that the destination (`kipsend-sns` if `ses:setup` created it) is enabled and
points at the printed topic. After a run with another `--topic` it still points at the old
one, and bounces and complaints stop reaching Kipsend until you edit it.

Add the printed lines to `deploy/env`, run `deploy/install.sh` again, then add the
[Postfix relay settings](#postfix-settings). Later runs keep them. After that, run the same
command with `ses:subscribe` in place of `ses:setup us-east-1`. That subscribes
`<KIP_BASE_URL>/events/ses` to the topic; read the web server notes under
[Subscribing the Events Endpoint](#subscribing-the-events-endpoint) first.

Kipsend reads the AWS credentials from the environment for these two commands and does not
store them. They need these IAM actions:

- `sns:CreateTopic`, `sns:GetTopicAttributes`, `sns:SetTopicAttributes`, `sns:Subscribe`
- `ses:CreateConfigurationSet`, `ses:CreateConfigurationSetEventDestination`,
  `ses:CreateEmailIdentity`, `ses:GetEmailIdentity`

SMTP credentials and production access (steps 4 and 5 below) are still yours to do in the
console. To set up everything by hand instead, do all five steps there.

1. **Verify your domain with Easy DKIM.** In SES, add your domain as an identity and
   choose Easy DKIM. SES shows three CNAME records. Publish all three at your DNS host.
   Kipsend cannot generate these for you. Wait until SES shows the identity as verified.
2. **Create a configuration set named `kipsend`.** (If you want a different name, set
   `KIPSEND_SES_CONFIG_SET` to match.) Kipsend adds the headers `X-SES-CONFIGURATION-SET`
   and `X-Kipsend-Id` to every message in relay mode. SES overwrites our own Message-ID,
   so `X-Kipsend-Id` is how Kipsend matches each event back to the message it sent.
3. **Add an SNS event destination to that configuration set.** Create an SNS topic, then
   point the destination at it for these event types: Send, Delivery, Bounce, Complaint,
   DeliveryDelay and Reject. Kipsend finds the message again through the `X-Kipsend-Id`
   header, which SES includes in the `mail.headers` of each event from a configuration
   set. Do not rely on the identity-level notifications instead: they carry headers only
   when "Include original headers" is turned on for that identity. If events arrive but
   messages stay in "accepted", the setup page will say so, and the first thing to check
   is that the event has `mail.headers` with `X-Kipsend-Id` in it.
4. **Create SMTP credentials** in SES. These are separate from your normal AWS keys. You
   will put them in the Postfix password file below.
5. **Request production access** so you can send to addresses you have not verified.

### Subscribing the Events Endpoint

In SNS, subscribe this URL to the topic, over HTTPS:

```
https://<your host>/events/ses
```

Kipsend confirms the subscription on its own. A few things to know before you do this:

- **Set a body size limit at your web server.** Kipsend can only check the size of a
  request after PHP has already read it, so the web server needs its own cap for
  `/events/ses`. In nginx, for example, add `client_max_body_size 256k;` to that location.
- **Let the path through Cloudflare or any bot challenge.** Amazon cannot solve a
  challenge page. Allow `/events/ses` through any bot rule, firewall rule or challenge
  you have in front of the server.
- **Set `KIP_TRUSTED_PROXY` if you run behind a proxy or Cloudflare.** The endpoint is
  rate limited per client address (300 posts a minute). Behind a proxy, every request
  looks like it comes from the proxy unless Kipsend is told to trust it, so the limit
  would count Amazon and everyone else together.
- **Only Amazon can post here.** The endpoint accepts only messages signed by Amazon from
  the SNS topic you configure, and it rejects anything older than 14 days. Anything else
  is refused.

## Setting Up Azure Communication Services

Do these steps in the Azure portal, in the region you will send from.

1. **Create the resources.** Create a Communication Services resource, then an Email
   Communication Services resource, and connect the email resource to it.
2. **Add and verify your custom domain.** In the email resource, add your domain and
   publish the DKIM records Azure shows during domain verification. Then create a
   MailFrom address on that domain (for example `mail@notice.yourdomain.example`). Wait
   until Azure shows the domain as verified. Kipsend cannot generate these DNS records
   for you.
3. **Connect the domain to the Communication Services resource** so it can send from it.
4. **Copy the endpoint and a key.** They are on the Communication Services resource's
   Keys page. The endpoint looks like `https://<your resource>.communication.azure.com`.
   Kipsend refuses any endpoint that is not an HTTPS address under
   `*.communication.azure.com`, so a mistyped host cannot receive your signed requests.
5. **Set the environment variables** from the table below in `deploy/env` and run
   `deploy/install.sh` again. The events secret must be a long random string (at least 16
   characters). Generate it with `openssl rand -hex 24` or a password manager, and never
   commit it anywhere.
6. **Create the Event Grid subscription.** On the Communication Services resource, create
   a system topic and an event subscription with event type
   `EmailDeliveryReportReceived`, delivered by webhook to
   `https://<your host>/events/acs`. On the Delivery Properties tab, add a custom header
   named `X-Kipsend-Events-Key` whose value is exactly your `KIPSEND_ACS_EVENTS_SECRET`.
   Azure validates the endpoint when you create the subscription, and Kipsend answers
   that handshake without needing the header, so validation goes through. Every real
   delivery report carries the header, and reports without the right value are refused.

The same web-server notes as for SES apply: set a body size limit for `/events/acs`
(`client_max_body_size 256k;` in nginx), let the path through Cloudflare or any bot
challenge, and set `KIP_TRUSTED_PROXY` when you run behind a proxy so the rate limit
counts real client addresses.

### What the Setup Page Checks

The admin page at `/provider` walks an ACS checklist: the endpoint is set, the access key
is set (it is never displayed), the events secret is set, Event Grid is sending reports
(with the exact URL to subscribe and the header name to set, but never the secret
value), events are arriving, the last error from Azure if there was one, and whether any
messages are stuck. If something is off, start there.

### Key Rotation

Azure lets you regenerate the access key on the Keys page. After regenerating, update
`KIPSEND_ACS_ACCESS_KEY` in `deploy/env` and run `deploy/install.sh` again. Sends made between
the two steps fail with a plain error; send the message again once the new key is in place.
To change the events secret, set the new value in `deploy/env`, run `deploy/install.sh` again
and edit the custom delivery header on the Event Grid subscription to match; reports carrying the old value are refused as soon as
the installer has restarted the app.

### Confirmed by the 2026-11-16 Live Test

A live relay through Azure settled the open questions. Azure echoes the
Operation-Id Kipsend supplies: it comes back as the id in the 202 body, as the
`messageId` in every delivery report, and inside the `internetMessageId`, so
correlation needs no fallback key. The report payload carries `sender`, `recipient`,
`internetMessageId`, `messageId`, `status`, `deliveryStatusDetails` and
`deliveryAttemptTimestamp` (lowercase s, and Kipsend reads that spelling). The payload carries no custom headers, so whether a header
survived into the delivered mail can only be checked in a real inbox. A display name
on the from address is accepted. Two setup notes the Azure docs understate: the
Email Services resource takes location `global` with data location `unitedstates`,
and the managed domain is only linked to the Communication Services resource through
`properties.linkedDomains` on a plain resource PUT.

### Live-Test Runbook (Owner Only, 10 USD Hard Cap)

Postfix-only mode needs none of this. This runbook is for the owner's first live send
through Azure, to confirm what the public documentation leaves open (whether the event
`messageId` equals the caller's Operation-Id, what the 202 body returns, whether custom
headers survive, and the real payload shapes).

**Prerequisites:** your ACS connection string's endpoint and access key (from the Keys
page), the events secret you set, and a staging copy of Kipsend on a public HTTPS URL
(a free tunnel is fine). No credentials belong in chat or in any file that gets committed.

**Budget and stop rules, all binding:**

- Hard cap **10 USD total** across ACS sends and any Azure resources. Before starting,
  set an Azure budget alert at 5 USD for the resource group (Cost Management, Budgets).
- At most **25 emails in total**, sent one at a time, to your own inboxes (one Gmail,
  one Outlook.com or Microsoft 365 address, one address at a third provider) plus at
  most three addresses that will bounce (a nonexistent mailbox at a domain you control,
  never a third party).
- **Stop at once** if Azure Cost Management shows 5 USD or more, if any send returns an
  unexpected 4xx other than 429, or if the throttle (30 a minute, 100 an hour) is hit.
  Do not raise limits or buy anything.
- No bulk sends, no loops, no scheduled jobs, no engagement tracking, no new paid Azure
  resources beyond a Communication Services resource, an Email Communication Service
  with its domain, and an Event Grid system topic subscription. Reuse an existing
  resource where you already have one.

**Steps:**

1. On the staging copy, set the four environment variables
   (`KIPSEND_PROVIDER=acs`, `KIPSEND_ACS_ENDPOINT`, `KIPSEND_ACS_ACCESS_KEY`,
   `KIPSEND_ACS_EVENTS_SECRET`) and start the app on its public HTTPS URL.
2. Create the Event Grid subscription (event type `EmailDeliveryReportReceived`, webhook
   to `/events/acs`, custom header `X-Kipsend-Events-Key`). Confirm the setup page shows
   the handshake went through and the subscription's provisioning state in Azure turns
   Succeeded.
3. Send one message through Kipsend's API to your Gmail address. Capture the 202 response
   body and headers (redact the key) and the first Event Grid delivery for it. Paste the
   sanitized event JSON and the 202 body back for comparison.
4. Compare, and settle the open questions: does the event `messageId` equal our
   `Operation-Id`; does it equal the body `id`; is `internetMessageId` present; is
   `X-Kipsend-Id` visible anywhere; what are the real payload size and shape? If the
   event `messageId` matches neither the supplied `Operation-Id` nor the body `id`,
   **stop and report**: the correlation design needs a different key and the plan needs
   revising before any further work.
5. Send to the Outlook.com address and to one deliberately bad address. Confirm the setup
   page shows events arriving and the dashboard shows the messages `delivered` and
   `bounced`. Send one message with an unsubscribe link and check the headers survive.
6. Record outcomes (no secrets), then clean up: delete the test Event Grid subscription,
   and delete the resource group too if it was created only for this test. Report the
   total Azure spend, and say so plainly if it exceeded the cap.

## Postfix Settings

`deploy/install.sh` writes `/etc/postfix/main.cf` from its own template, which does not have
these lines, so add them yourself once. Until you do, Postfix delivers mail directly instead
of relaying, even with `KIPSEND_PROVIDER=ses`. Later runs keep the six lines as you left them
for as long as `KIPSEND_PROVIDER` is `ses` and `relayhost` is set. Anything else you add to
`main.cf` is replaced by the template.

Add these lines to `/etc/postfix/main.cf`. Change the region in the hostname if you send
from somewhere other than `us-east-1`.

```
relayhost = [email-smtp.us-east-1.amazonaws.com]:587
smtp_sasl_auth_enable = yes
smtp_sasl_password_maps = hash:/etc/postfix/sasl_passwd
smtp_sasl_security_options = noanonymous
smtp_tls_security_level = encrypt
smtp_tls_note_starttls_offer = yes
```

Create `/etc/postfix/sasl_passwd` with your SES SMTP credentials on one line:

```
[email-smtp.us-east-1.amazonaws.com]:587 SMTP_USERNAME:SMTP_PASSWORD
```

Lock the file down, build the lookup table, and reload Postfix:

```
chmod 0600 /etc/postfix/sasl_passwd
postmap /etc/postfix/sasl_passwd
systemctl reload postfix
```

## Environment Variables

Set these in `deploy/env`, then run `deploy/install.sh` again. It rewrites
`/etc/postfix/main.cf` and keeps the Amazon SES [relay settings](#postfix-settings) you added.

| Variable | What it does |
| --- | --- |
| `KIPSEND_PROVIDER` | Set to `ses` or `acs` for relay mode. Leave it unset for Postfix-only. A typo here stops the app, the log tailer and cron at boot, on purpose, so a misspelled provider can never quietly send mail the wrong way. |
| `KIPSEND_SES_TOPIC_ARN` | The ARN of the SNS topic that receives your SES events. Events from any other topic are refused. |
| `KIPSEND_SES_REGION` | The region you send from, for example `us-east-1`. It must match the topic's region. |
| `KIPSEND_SES_CONFIG_SET` | The configuration set name. Defaults to `kipsend`. |
| `KIPSEND_ACS_ENDPOINT` | Your Azure Communication Services resource address, `https://<resource>.communication.azure.com`. Anything else is refused. |
| `KIPSEND_ACS_ACCESS_KEY` | A key from the resource's Keys page. It signs every REST request and is never shown or logged. |
| `KIPSEND_ACS_EVENTS_SECRET` | A long random string (at least 16 characters). The Event Grid subscription must send the same value in an `X-Kipsend-Events-Key` header; reports without it are refused. |

## What Changes in the DNS Checks

In relay mode, Amazon sends and signs the mail, so several checks stop making sense. The
domain page and the checks adjust:

- **SPF** should be `v=spf1 include:amazonses.com ~all`, not your server's address.
- **Reverse DNS (PTR)** is marked "Not needed with SES".
- **The local OpenDKIM key** is marked "Not needed with SES". Publish the three Easy DKIM
  CNAME records SES shows for the domain instead. Kipsend cannot generate or check them.
- **Bounce MX and bounce SPF** are marked "Not needed with SES". Bounces return to Amazon
  unless you set a custom MAIL FROM domain in SES, so you do not publish a bounce MX or a
  bounce SPF record for this server.

DMARC works the same as before. A new domain activates once its SPF check passes, with no
bounce records needed.

In acs mode the same adjustments apply with Azure's values. **SPF** should be
`v=spf1 include:spf.protection.outlook.com ~all`, and Kipsend accepts that include as
Azure's own record rather than auditing it. **Reverse DNS**, **the local OpenDKIM key**
and **bounce MX and bounce SPF** are marked "Not needed with Azure"; publish the DKIM
records the Azure portal shows during domain verification instead. DMARC is still yours
to publish, and a domain activates once its SPF check passes.

## Troubleshooting

The admin page at `/provider` walks through the same list. If something is off, start
there.

- **Amazon has not contacted the server.** Subscribe `https://<your host>/events/ses` in
  SNS over HTTPS, and allow that path through Cloudflare or any bot challenge.
- **Amazon asked to subscribe but we could not confirm it.** Check that this server can
  reach the internet over HTTPS. Then delete the subscription in SNS and subscribe again.
- **The topic region does not match.** SES and SNS must be in the same region. Set
  `KIPSEND_SES_REGION` to that region.
- **No events are arriving.** Check that the configuration set sends events to your topic
  and is named `kipsend` (or whatever `KIPSEND_SES_CONFIG_SET` says).
- **Messages are stuck.** If SES accepted a message more than an hour ago and there is
  still no outcome, events are probably not arriving. Work through the points above.
- **Events are refused.** Make sure `KIPSEND_SES_TOPIC_ARN` is exactly the topic you
  subscribed, and that your web server is not blocking or shrinking the request.

## Going Back to Postfix-Only

1. Remove `KIPSEND_PROVIDER` (and the other `KIPSEND_SES_*` variables if you like) from
   `deploy/env`.
2. Run `deploy/install.sh` again. It rewrites `/etc/postfix/main.cf`, which drops the
   `relayhost` and `smtp_sasl_*` lines you added for the relay.
3. Check that Postfix no longer relays: `postconf -h relayhost` prints an empty line.
4. Follow the [deploy guide](deploy.md) for your SPF record, reverse DNS and warm-up.
   Your own IP address starts without a reputation, so plan for the four-week warm-up.
