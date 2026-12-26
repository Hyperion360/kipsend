# Webhooks

Webhooks tell your app what happened to the mail it sent. When a message is delivered, bounces or draws a complaint, Kipsend sends a signed JSON request to a URL you choose.

## Set one up

1. Open **Webhooks** in the dashboard (admins only) and add a URL, the events you want, and optionally one domain.
2. Copy the signing secret. It is shown once. If you lose it or it leaks, press Make New Secret on the webhook page, confirm, and put the new secret in your app straight away. Until you do, your app still accepts the old one, so anyone with a leaked copy can still forge requests. Kipsend signs with the new secret from then on (requests already being sent may still carry the old one). Deliveries your app rejects in the meantime are retried on the schedule below.
3. Open the webhook and press **Send Test Event**. Your app should answer with a 2xx status.

The URL must start with `https://` and must point to a public address. Addresses inside a private network, loopback, link-local and other reserved ranges are refused, both when you save the webhook and again before every delivery. On a development machine you can allow `http://` by setting `KIPSEND_WEBHOOKS_ALLOW_HTTP=1`. That only relaxes the scheme; private addresses stay blocked.

Run the sender next to the log reader:

    bin/kipsend-webhooks          # runs until stopped (SIGTERM is a clean stop)
    bin/kipsend-webhooks --once   # sends what is due now, then exits

Run one copy only.

## Events

| Event | When |
| --- | --- |
| `message.delivered` | The receiving server accepted the message. |
| `message.deferred` | The receiving server asked us to try again later. Sent for each deferral. |
| `message.bounced` | The message was refused, now or in a late bounce report. |
| `message.expired` | We gave up retrying and returned the message. |
| `message.complained` | The recipient reported the message as abuse. |
| `message.suppressed` | A recipient was skipped at send time because the address is on the do-not-send list. Nothing was sent. |
| `suppression.added` | An address was added to the do-not-send list by a bounce, a complaint, a run of soft failures or a one-click unsubscribe. |
| `suppression.removed` | An address left the list: removed in the dashboard, lifted by a later delivery (soft bounce), or expired. |
| `domain.paused` | The automatic safety stop paused a sending domain because its bounce or complaint rate went over the limit. `data.reason` says why. |
| `domain.dns_failed` | A scheduled DNS check found a required record broken on an active domain. Sent once when it turns bad, not on every check. `data.checks` lists what failed. |
| `webhook.test` | Sent only by the Send Test Event button, to that webhook alone. |

An event is recorded in the same database transaction as the change it describes, so you never hear about something that did not happen. A new webhook only receives events that happen after it was created. Events that happen while a webhook is switched off are not sent to it later.

## What a request looks like

Every request is a `POST` with a JSON body:

    {
      "id": "evt_3f9c0a6e51d24b87a1c0e2f4",
      "event": "message.bounced",
      "created_at": "2026-11-07T09:00:01Z",
      "data": {
        "domain": "example.com",
        "message_id": "msg_0123456789abcdef01234567",
        "to": "ghost@dest.example",
        "dsn": "5.1.1",
        "smtp_reply": "host mx.dest.example said: 550 5.1.1 User unknown",
        "type": "hard",
        "relay": "mx.dest.example",
        "occurred_at": "2026-11-07 09:00:01"
      }
    }

`id` is unique per event and does not change between retries. `type` is `hard`, `soft` or `none`. `occurred_at` is UTC. The subject and body of the message are never included.

`suppression.added` carries `email`, `reason`, `source` and a short `detail`. `suppression.removed` carries `email`, the earlier `reason` and a `source` of `dashboard`, `delivery` or `expired`. `message.suppressed` carries the message fields and the suppression `reason`. `message.complained` carries the message fields and `source`, with no delivery reply.

## Headers

| Header | Value |
| --- | --- |
| `Content-Type` | `application/json` |
| `X-Kipsend-Event` | The event name, such as `message.bounced`. |
| `X-Kipsend-Delivery` | The id of this delivery attempt. |
| `X-Kipsend-Timestamp` | Unix time in seconds when the request was signed. |
| `X-Kipsend-Signature` | `sha256=` followed by a hex HMAC, described below. |

## Verify the signature

The signature is an HMAC-SHA256, keyed with your webhook secret, over the timestamp, a dot, and the raw request body exactly as received. Compute it from the raw bytes, not from re-encoded JSON. Reject requests whose timestamp is more than five minutes old so a captured request cannot be replayed.

PHP:

    $secret = getenv('KIPSEND_WEBHOOK_SECRET');
    $body   = file_get_contents('php://input');
    $ts     = $_SERVER['HTTP_X_KIPSEND_TIMESTAMP'] ?? '';
    $sent   = $_SERVER['HTTP_X_KIPSEND_SIGNATURE'] ?? '';

    $expected = 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $secret);
    $fresh    = ctype_digit($ts) && abs(time() - (int) $ts) <= 300;

    if (!$fresh || !hash_equals($expected, $sent)) {
        http_response_code(401);
        exit;
    }
    $event = json_decode($body, true);
    http_response_code(204);

Any language:

    signed    = timestamp + "." + raw_body
    expected  = "sha256=" + hex( HMAC_SHA256(key = secret, message = signed) )
    if abs(now - timestamp) > 300 seconds: reject
    if not constant_time_equal(expected, header "X-Kipsend-Signature"): reject
    otherwise: accept, and answer with a 2xx status

## Delivery and retries

- A delivery succeeds on any `2xx` answer. Anything else, a timeout or a connection error counts as a failure.
- Each request waits at most 10 seconds. Redirects are not followed.
- After a failure the next attempt is made after 1 minute, then 5 minutes, 30 minutes, 2 hours and 6 hours. The sixth failed attempt is final and the delivery is marked dead.
- Delivery is at least once. If your app might see the same event twice, ignore an `id` you have already handled.
- Each webhook page lists recent attempts with the status, time taken and the first 500 characters of your reply. **Redeliver** sends that event again as a fresh attempt, with the same `id`.
- Delivery history older than the retention period (30 days by default) is deleted.
