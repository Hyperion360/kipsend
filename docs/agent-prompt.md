# Setup Prompt for a Coding Assistant

Paste the block below into your coding assistant, inside your app's project, to have it send mail through Kipsend. Put your API key in your app's environment as `KIPSEND_API_KEY` and never paste it into the chat.

The full details are in [api.md](api.md), [webhooks.md](webhooks.md) and [integration.md](integration.md).

```text
Connect this app to Kipsend, a self-hosted email sending API. First read how this app
sends mail and handles background work, then follow its conventions. Do not add a
library if the app can already make HTTPS calls. The names below come from the Kipsend
files api.md, webhooks.md and integration.md; everything you need is here.

CONFIGURATION
- Read KIPSEND_URL (the server's base address, such as https://mail.example.com) and
  KIPSEND_API_KEY (starts with ks_) from the environment.
- Never hard-code them, commit them, log the key, or send it to a browser or mobile
  app. All Kipsend calls happen on the server side.
- If the app has an example environment file, add both names with empty values.
- Do not ask me to paste the key into this chat.
- Ask me for the From address. It must use a domain that is set up on the Kipsend server.

SENDING
POST $KIPSEND_URL/v1/send with these headers:
  Authorization: Bearer $KIPSEND_API_KEY
  Content-Type: application/json
  Idempotency-Key: <unique token for this one message>

JSON body:
- from (required): orders@example.com or Name <orders@example.com>
- to (required): one address as a string, or a list of addresses
- subject (required)
- text and html: at least one is required; send both if you can
- reply_to (optional): one address
- headers (optional): object of strings. Only List-Unsubscribe, List-Unsubscribe-Post,
  List-Id, Precedence, Auto-Submitted, References and In-Reply-To are accepted.
- unsubscribe (optional, true or false): true adds a one-click unsubscribe link. Use it
  for newsletters and other bulk mail, not for password resets, sign-in codes or
  receipts.
- attachments (optional): a list of {"filename", "content" (base64), "content_type"
  (optional)}. Off unless the server's operator turned them on; if it answers
  attachments_disabled, tell me and do not send the message without the files. At most
  10 files and 5 MB decoded in total, and total size times recipients at most 10 MB.
Addresses must be plain ASCII name@domain. text and html together are limited to 2 MB.
The whole request is limited to 2 MB, or 8 MB with attachments on.

A 202 reply means queued, not delivered:
  {"messages": [{"id": "msg_...", "to": "ana@example.net", "status": "queued"}]}
There is one entry per recipient. status is queued, accepted (a relay provider took
it), suppressed (on the do-not-send list, so skipped) or failed; reason may be present
to say why. Check every entry, not only the HTTP status. Do not crash on a status you do
not know. Store each id.
Do not resend a failed entry automatically: when the server sends through a relay
provider, it may have gone out anyway. Report it. GET on the message cannot prove that
it did not arrive. Resend only if a duplicate is acceptable or a person has confirmed it
did not arrive. Then make a new request with a new Idempotency-Key addressed only to that
recipient, never the whole list: the old key only returns the same answer, and the whole
list sends again to everyone already queued. Never resend if reason is
recipient_domain_invalid.

IDEMPOTENCY AND RETRIES
- Make one Idempotency-Key per logical message (a UUID works; letters, digits and
  . _ : - are allowed). Store it with the exact request body before the first attempt.
- Every retry of that message uses the same key and a byte-identical body. Do not
  rebuild the JSON: different key order or whitespace is a different request.
- A different message gets a new key. A key is kept for at least 24 hours, so stop
  retrying a message within 24 hours of its first attempt and report it instead.
- A repeated request returns the first answer with the header
  Idempotent-Replayed: true. Its statuses are frozen, so look the message up instead.

ERRORS
Errors look like {"error": {"code": "...", "message": "..."}}. Branch on the HTTP status
and code, never on message. The web server in front of Kipsend can also answer 413 or
429 with no JSON, so do not assume the body parses.

- Timeout, connection error, 500, 502, 503 or 504: retry with exponential backoff and
  jitter, with a maximum number of attempts. Exceptions are listed below.
- 429 with no JSON code: retry with backoff.
- 429 recipient_rate: too many messages to one address in the last hour. Retry much
  later, not after a few seconds. The default is 5 an hour. If this app sends many
  messages to a single inbox, such as a contact form or admin alerts, tell the user
  before you build it: only the server's operator can raise the limit.
- 429 daily_limit or abuse_limit: these clear only after 00:00 UTC. Schedule the retry
  for after that; backoff in seconds is useless.
- 429 warmup_limit: try again tomorrow.
- 503 sending_paused: wait the number of seconds in Retry-After, then retry. A
  person has to resume sending, so report it if it keeps happening.
- 500 unsubscribe_unavailable: do not retry. It is a server setting; tell the operator.
- 409 idempotency_in_progress: wait the number of seconds in Retry-After, then retry
  with the same key. If it does not clear, stop: the first attempt may have sent. Report
  it so a person can check the Messages page in the Kipsend dashboard. Do not switch to
  a new key.
- 422 idempotency_key_reused: do not retry and do not switch keys. An earlier attempt
  with a different body used this key and may have been sent. Report it.
- Every other 4xx: do not retry. Log the code and fix the request. This includes
  401 unauthorized, 403 domain_not_allowed, 413, 422 content_flagged,
  422 recipient_suppressed (stop mailing that address) and
  422 recipient_domain_invalid.

If the app has a job queue, send from it so retries and long waits survive a restart.

LOOKING UP A MESSAGE
GET $KIPSEND_URL/v1/messages/{id} with the same Authorization header. Only the key that
sent a message can read it; anything else is 404 not_found. The reply includes id,
from_email, to_email, subject, status, detail, created_at, updated_at and events. status
is queued, accepted (a relay provider took it; no outcome reported yet), delivered,
deferred, bounced, expired, failed or suppressed; treat an unknown value as still
pending.

WEBHOOKS (optional; ask me first)
Add an HTTPS POST endpoint. I create the webhook in the Kipsend dashboard and put its
signing secret in KIPSEND_WEBHOOK_SECRET. The endpoint must be public and exempt from
CSRF and login checks, because the signature is its protection.
- Headers: X-Kipsend-Signature, X-Kipsend-Timestamp (Unix seconds), X-Kipsend-Event.
- Expected signature: "sha256=" followed by the hex HMAC-SHA256, keyed with the secret,
  of timestamp + "." + raw body. Use the raw bytes, not re-encoded JSON.
- Compare with X-Kipsend-Signature using a constant-time function.
- Reject with 401 if the signature does not match or the timestamp is older than five
  minutes (also reject one more than five minutes in the future).
- The body is {"id", "event", "created_at", "data"}. data.message_id and data.to
  identify the message where the event has one. Events: message.delivered,
  message.deferred, message.bounced, message.expired, message.complained,
  message.suppressed, suppression.added, suppression.removed, domain.paused,
  domain.dns_failed, webhook.test.
- Answer 2xx quickly and do slow work afterwards. The same event can arrive more than
  once, so ignore an id you have already handled.

FINISH
1. Add tests that do not call the real server: success, a non-retried 422, a retried
   5xx that reuses the key and body, and (if added) a bad webhook signature.
2. Ask me for a test recipient, send one message, then call
   GET $KIPSEND_URL/v1/messages/{id} until status is no longer queued, for a few
   minutes at most. accepted is a final answer for this check: stop there, since the
   provider's report can arrive much later. Show me the result.
3. Tell me what you changed and which environment variables to set.
```
