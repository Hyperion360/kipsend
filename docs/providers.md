# Choosing a Mail Provider

Kipsend can send mail two ways. You pick one with a single setting, and you can switch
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

SES bills per message. Kipsend adds no cost of its own. Check Amazon's current pricing
before you switch, and note that new SES accounts start in a sandbox with strict limits
until you ask for production access.

## Setting Up Amazon SES

Do these steps in the AWS console, in the region you will send from (for example
`us-east-1`).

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

## Postfix Settings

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

Set these where Kipsend reads its environment, then reload the app.

| Variable | What it does |
| --- | --- |
| `KIPSEND_PROVIDER` | Set to `ses` for relay mode. Leave it unset for Postfix-only. A typo here stops the app, the log tailer and cron at boot, on purpose, so a misspelled provider can never quietly send mail the wrong way. |
| `KIPSEND_SES_TOPIC_ARN` | The ARN of the SNS topic that receives your SES events. Events from any other topic are refused. |
| `KIPSEND_SES_REGION` | The region you send from, for example `us-east-1`. It must match the topic's region. |
| `KIPSEND_SES_CONFIG_SET` | The configuration set name. Defaults to `kipsend`. |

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

1. Unset `KIPSEND_PROVIDER` (and the other `KIPSEND_SES_*` variables if you like), then
   reload the app.
2. Remove the `relayhost` line and every `smtp_sasl_*` line from `/etc/postfix/main.cf`.
   Remove `smtp_tls_security_level` and `smtp_tls_note_starttls_offer` too if you added
   them only for SES.
3. Reload Postfix: `systemctl reload postfix`.
4. Follow the [deploy guide](deploy.md) for your SPF record, reverse DNS and warm-up.
   Your own IP address starts without a reputation, so plan for the four-week warm-up.
