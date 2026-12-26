# API

Kipsend has two endpoints. Both speak JSON and both need an API key.

- `POST /v1/send` queues one message for each recipient.
- `GET /v1/messages/{id}` shows what happened to one message.

An operator creates keys in the dashboard (**API Keys**) or with `kipsend key:create`. A key is shown once, so store it when you get it. Keys look like `ks_` followed by 40 characters from 0 to 9 and a to f.

## Sign In With a Key

Send the key in the `Authorization` header on every request:

```
Authorization: Bearer ks_0123456789abcdef0123456789abcdef01234567
```

A missing, malformed or revoked key gets a `401` with the code `unauthorized`. A key can be tied to one sending domain, and it has a daily message limit and a content policy. The operator sets all three.

## Send a Message

```
POST /v1/send
Content-Type: application/json
```

```bash
curl -sS https://mail.example.com/v1/send \
  -H "Authorization: Bearer $KIPSEND_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "from": "Example Shop <orders@example.com>",
    "to": ["ana@example.net", "ben@example.org"],
    "subject": "Your order has shipped",
    "text": "Your order is on its way.",
    "html": "<p>Your order is on its way.</p>",
    "reply_to": "help@example.com",
    "unsubscribe": true
  }'
```

### Request fields

| Field | Type | Required | What it does |
| --- | --- | --- | --- |
| `from` | string | yes | The sender: `orders@example.com` or `Name <orders@example.com>`. The domain must be set up, verified and active, and your key must be allowed to use it. The name is limited to 200 bytes. |
| `to` | string or list of strings | yes | One address or up to 50. Duplicates are merged and addresses are lowercased. Each recipient becomes its own message with its own id. |
| `subject` | string | yes | 1 to 900 characters. |
| `text` | string | one of `text` or `html` | The plain-text body. |
| `html` | string | one of `text` or `html` | The HTML body. Send both for the best results. |
| `reply_to` | string | no | One address for replies. |
| `headers` | object of strings | no | Extra headers. Only these names are accepted: `List-Unsubscribe`, `List-Unsubscribe-Post`, `List-Id`, `Precedence`, `Auto-Submitted`, `References`, `In-Reply-To`. Values cannot contain line breaks. |
| `attachments` | list of objects | no | Files to send with the message. Refused unless the operator turned them on. See [Attachments](#attachments). |
| `unsubscribe` | true or false | no | When true, Kipsend adds a signed one-click unsubscribe link and the matching headers. The link works for 30 days after the send, or longer if the operator sets `KIPSEND_UNSUBSCRIBE_DAYS`. Needs `KIPSEND_SECRET` on the server. |

Addresses must be plain `name@domain` forms. Quoted local parts and bracketed IP domains are refused.

`text` and `html` together can be at most 2 MB (2,097,152 bytes), with attachments on or off. With attachments on, more is refused with `body_too_large`; with them off, a request that large is already over the body limit below and gets a `413`.

The whole request body can be at most 2 MB, or 8 MB on a server with attachments turned on. A larger one is refused with `413` `request_too_large` before it reaches Kipsend. One client address can hold at most 10 connections to `/v1` open at once; more get a `429`.

### Attachments

Attachments are off by default. When they are off, a request whose `attachments` holds anything other than `null` or an empty list is refused with `attachments_disabled`. Nothing is sent without its files.

```json
"attachments": [
  {"filename": "invoice.pdf", "content_type": "application/pdf", "content": "JVBERi0xLjQK..."}
]
```

| Field | Required | Rules |
| --- | --- | --- |
| `filename` | yes | 1 to 200 bytes of UTF-8, with no control characters, line separators, text direction overrides, double quotes, slashes or backslashes. |
| `content` | yes | The file, base64 encoded. Line breaks and spaces are allowed. |
| `content_type` | no | A lowercase `type/subtype` of at most 127 bytes, using `a-z`, `0-9`, `.`, `+` and `-`, with no parameters. `message/*` and `multipart/*` are refused. Defaults to `application/octet-stream`. |

Limits for one request:

- At most 10 files.
- At most 5 MB (5,242,880 bytes) of files in total, counted after base64 decoding.
- The total file size times the number of different recipients can be at most 10 MB (10,485,760 bytes). That is 5 MB to two people, or about 200 KB to fifty.

The 8 MB request limit counts the base64 text, which is a third larger than the files, together with `text`, `html` and the rest of the JSON. The largest files and the largest `text` and `html` do not fit in one request. A relay provider can also set its own, smaller message limit.

**For operators:** to turn attachments on, set `KIPSEND_ATTACHMENTS=1` in `deploy/env` (or the file `KIPSEND_ENV_FILE` points to) and run the installer again. The installer copies that file over `/etc/kipsend/env` and sets the request limit of the web server and PHP to match, so editing `/etc/kipsend/env` by hand is not enough.

### Response

A successful request returns `202 Accepted`. Accepted means queued, not delivered. Follow the message to learn the outcome.

```json
{
  "messages": [
    {"id": "msg_3f2a9c0b7d1e4a5f8b6c2d10", "to": "ana@example.net", "status": "queued"},
    {"id": "msg_91c4e8a2b05d47f3a1e6c9d2", "to": "ben@example.org", "status": "suppressed", "reason": "hard_bounce"}
  ]
}
```

| Field | Meaning |
| --- | --- |
| `messages[].id` | The message id. Use it with `GET /v1/messages/{id}`. |
| `messages[].to` | The recipient. |
| `messages[].status` | `queued` (handed to the mail server), `accepted` (Azure mode: Azure took it), `suppressed` (skipped because the address is on the do-not-send list), or `failed` (could not be handed over). |
| `messages[].reason` | Present when the status is `suppressed` (why the address is listed), or `failed` with `recipient_domain_invalid`. It is not set when the handoff itself fails; look the message up and read `detail`. Do not resend a failed message automatically: through a relay provider it may have gone out anyway. |
| `content` | Only for keys whose content policy is Warn or Block: `score`, `rating`, `categories`, `flagged`. See [content-scoring.md](content-scoring.md). |
| `warnings` | A list of `{code, message}`. The only code today is `content_poor`, shown when the rating is Poor. |

If you send to one address and it is suppressed, you get a `422` with `recipient_suppressed` instead of a `202`. If every recipient has a domain that cannot receive mail, you get `recipient_domain_invalid`.

## Look Up a Message

```bash
curl -sS https://mail.example.com/v1/messages/msg_3f2a9c0b7d1e4a5f8b6c2d10 \
  -H "Authorization: Bearer $KIPSEND_KEY"
```

You can only look up messages sent with the same key. Any other id returns `404`.

```json
{
  "id": "msg_3f2a9c0b7d1e4a5f8b6c2d10",
  "public_id": "msg_3f2a9c0b7d1e4a5f8b6c2d10",
  "from_email": "orders@example.com",
  "to_email": "ana@example.net",
  "subject": "Your order has shipped",
  "status": "bounced",
  "detail": "550 5.1.1 <ana@example.net>: Recipient address rejected: User unknown",
  "created_at": "2026-11-07 14:02:11",
  "updated_at": "2026-11-07 14:02:19",
  "events": [
    {
      "recipient": "ana@example.net",
      "kind": "bounced",
      "type": "hard",
      "dsn": "5.1.1",
      "smtp_reply": "550 5.1.1 <ana@example.net>: Recipient address rejected: User unknown",
      "relay": "mx.example.net[203.0.113.9]:25",
      "event_at": "2026-11-07 14:02:19"
    }
  ],
  "content": {"score": 82, "rating": "Great", "categories": {}}
}
```

| Field | Meaning |
| --- | --- |
| `id`, `public_id` | The message id (both hold the same value). |
| `from_email`, `to_email`, `subject` | What was sent. The subject is cut at 255 characters. |
| `status` | `queued`, `accepted` (a relay provider took it and has not reported the outcome), `delivered`, `deferred` (the receiver said try later), `bounced`, `expired` (gave up retrying), `failed`, or `suppressed`. |
| `detail` | The latest server reply, or the reason for a suppressed or failed message. Can be null. |
| `created_at`, `updated_at` | UTC, formatted `YYYY-MM-DD HH:MM:SS`. |
| `events` | What has happened to the message, oldest first, up to 200. Empty until the first outcome is reported. |
| `events[].kind` | `sent`, `deferred`, `bounced` or `expired` report delivery. `complaint` means the recipient reported the message as abuse. `queued` marks a retry started from the dashboard. |
| `events[].type` | How the outcome was judged: `none`, `soft` (may work later) or `hard` (permanent). |
| `events[].dsn` | The enhanced status code, such as `5.1.1`. Can be null. |
| `events[].smtp_reply` | The receiving server's own words. Can be null. |
| `events[].relay` | The server that answered. Can be null. |
| `events[].event_at` | UTC time of the outcome. |
| `content` | The saved wording score, or null if the message was not scored. `categories` counts the kinds of phrases found, never the phrases themselves. |

`content` is returned whatever the key's content policy is, as long as scoring was on when the message was sent.

## Errors

Every error uses the same shape:

```json
{"error": {"code": "daily_limit", "message": "This API key has reached its daily sending limit."}}
```

Branch on `code`. The `message` is for people and may change. The code `content_flagged` also carries a `details` object with the score, rating, categories, flagged phrases and the key's `min_score`.

| HTTP | Code | What happened and what to do |
| --- | --- | --- |
| 400 | `invalid_json` | The body is not a JSON object. |
| 401 | `unauthorized` | The key is missing, wrong or revoked. |
| 403 | `domain_not_allowed` | Your key is tied to a different sending domain. |
| 404 | `not_found` | No message with that id for this key. |
| 409 | `idempotency_in_progress` | A request with the same `Idempotency-Key` is still running. The response carries `Retry-After: 2`. If the 409 does not clear, the first attempt may have sent before it failed, so check the Messages page in the dashboard before you try a new key. |
| 413 | `request_too_large` | The request body is over 2 MB, or 8 MB with attachments on. The web server answers this before the key is checked. |
| 422 | `idempotency_key_reused` | That `Idempotency-Key` was already used with a different body. |
| 422 | `invalid_idempotency_key` | The key is not 1 to 128 characters from `A-Z a-z 0-9 . _ : -`. |
| 422 | `invalid_from` | `from` is not a valid address, or its name is longer than 200 bytes. |
| 422 | `invalid_to` | `to` is empty, not a string or list, or holds a bad address. |
| 422 | `too_many_recipients` | More than 50 recipients. Split the request. |
| 422 | `invalid_subject` | The subject is missing, blank or over 900 characters. |
| 422 | `missing_body` | Neither `text` nor `html` was given. |
| 422 | `invalid_text`, `invalid_html` | The field is not a string. |
| 422 | `invalid_reply_to` | `reply_to` is not a valid address, or not a string. |
| 422 | `invalid_headers` | `headers` is not an object of strings. |
| 422 | `header_not_allowed` | The header name is not on the allowed list above. |
| 422 | `invalid_header` | A header value has a line break. |
| 422 | `header_too_long` | A custom header value is over 900 bytes. |
| 422 | `invalid_unsubscribe` | `unsubscribe` is not true or false. |
| 422 | `body_too_large` | `text` and `html` together are over 2 MB. Only with attachments on; with them off the request gets a `413` first. |
| 422 | `attachments_disabled` | `attachments` was given, but the server has them turned off. Ask the operator, or send without them. |
| 422 | `invalid_attachments` | `attachments` is not a list, or an entry lacks a string `filename` or `content`, or `content_type` is not a string. |
| 422 | `too_many_attachments` | More than 10 files. |
| 422 | `invalid_attachment_filename` | A filename breaks the rules above. |
| 422 | `invalid_attachment_type` | A `content_type` is malformed, or is `message/*` or `multipart/*`. |
| 422 | `invalid_attachment_content` | A `content` is not valid base64. |
| 422 | `attachments_too_large` | The files are over 5 MB in total, or their size times the number of recipients is over 10 MB. |
| 422 | `unknown_domain` | The `from` domain is not set up here, or is retired. |
| 422 | `domain_not_verified` | The domain is waiting for an operator to activate it. |
| 422 | `recipient_domain_invalid` | No recipient domain can receive mail. Fix the address. |
| 422 | `recipient_suppressed` | The only recipient is on the do-not-send list. Do not retry. |
| 422 | `content_flagged` | The key blocks wording that scores under its minimum. Soften the wording. |
| 429 | `daily_limit` | The key hit its daily limit (counted by UTC day). Try again after 00:00 UTC. |
| 429 | `abuse_limit` | The key recorded too many rows today, counting addresses that were skipped as suppressed or refused for a bad domain, which the daily limit does not count. The ceiling is the larger of 1000 and five times the key's daily limit (UTC day). Try again after 00:00 UTC. |
| 429 | `warmup_limit` | The server is still warming up its sending reputation and hit today's cap. Try tomorrow. |
| 429 | `recipient_rate` | Too many messages to one address in the last hour (default 5, set by the operator). |
| 500 | `unsubscribe_unavailable` | `unsubscribe: true` was asked for, but the server has no `KIPSEND_SECRET`. Tell the operator. |
| 503 | `sending_paused` | An operator, or the automatic safety stop, paused this key or domain. The message says why. An operator resumes it in **Settings** or with `kipsend resume`. The response carries `Retry-After: 900`; retry after that many seconds. Nothing is queued while paused. |

A request refused for any reason except `recipient_suppressed` and `recipient_domain_invalid` records nothing and sends nothing, so it is safe to fix and resend. Those two are the exception: the skipped message is recorded (and visible in the dashboard) before the error comes back.

## Good to Know

- **Delivery is asynchronous.** `202` means the mail server has the message. The receiving server may bounce it minutes later. Read it back with `GET /v1/messages/{id}`, or subscribe to [webhooks](webhooks.md) and skip polling.
- **Retry safely with `Idempotency-Key`.** Add the header `Idempotency-Key: <any unique token>` to `POST /v1/send`. A repeat within 24 hours returns the first answer and sends nothing (the response has `Idempotent-Replayed: true`). Without the header, a repeat sends again. The body must be identical byte for byte: the same JSON with different key order or whitespace is a different request and gets `422 idempotency_key_reused`. A key is kept for at least 24 hours (expired keys are purged hourly), so do not rely on an exact cutoff. The replayed body is the original answer, frozen: its `status` stays `queued` even after delivery, so read the current status with `GET /v1/messages/{id}` using the id in that body.
- **One request, many messages.** Each address in `to` gets its own message and its own copy, so recipients never see each other.
- **Addresses must be plain ASCII.** Addresses with non-ASCII characters (internationalized domain names or local parts) are refused with `invalid_to`, `invalid_from`, or `invalid_reply_to`, depending on the field. Convert a domain to its `xn--` form before sending.
- **Blocked by a list?** If mail to a big provider starts failing, see the [blocklist runbook](blocklist-runbook.md).
