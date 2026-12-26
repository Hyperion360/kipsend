# Sending From Your Apps

Your apps can reach Kipsend two ways. Pick by what the app can do. To have a coding
assistant do the JSON API wiring, paste in the [setup prompt](agent-prompt.md).

| Your app | Use | Why |
| --- | --- | --- |
| An old PHP app (5.6 or similar) you do not want to touch much | SMTP submission on port 587 | Nothing to learn. Point `mail()` or a small snippet at the server. |
| A Kip app, or anything that can make an HTTPS call | The JSON API | Message ids, status lookups, webhooks, and a built-in unsubscribe link. |

Both paths end at the same Postfix, so both are signed with your domain's DKIM key. The
API is the better path when you can use it: it records each message, so you can look it up
later (see [api.md](api.md)). Mail sent by SMTP is signed and delivered the same way, but
the app does not hand you an id.

## Before You Start

- The sending domain is added and active, and `kipsend domain:check example.com` is clean.
- For SMTP: you made a login with `kipsend-smtp-user add legacy-site` (see
  [deploy.md](deploy.md)). Keep its password in the app's private config, not in the
  code repository.
- For the API: you made a key with `kipsend key:create` or in the dashboard.
- The `From` address uses the domain you set up. The API and port 587 both refuse any
  other domain.

## From an Old PHP App Through Port 587

The server accepts logins on port 587 and requires encryption first. That means the app
must do three things in order: connect in plain text, ask for STARTTLS (an upgrade to an
encrypted connection), then log in. Two details trip up old PHP:

- The server accepts TLS 1.2 or newer only. PHP 5.6 can speak TLS 1.2, but you must ask for
  it by name. The snippet below does.
- PHP's built-in `mail()` on Windows reads `SMTP` and `smtp_port` from `php.ini`, but it
  cannot encrypt or log in. Do not point it at port 587. On Linux, `mail()` runs the program
  named in `sendmail_path`.

### Option A: keep calling `mail()`

Set `sendmail_path` in `php.ini` to any sendmail-compatible program that supports STARTTLS
and a login, configured for host `mail.example.com`, port 587, STARTTLS on, and the login
you created. Then your existing code keeps working:

```php
$headers = "From: Example Shop <orders@example.com>\r\n"
         . "Content-Type: text/plain; charset=utf-8\r\n";
mail('ana@example.net', 'Your order has shipped', 'Your order is on its way.', $headers, '-f orders@example.com');
```

The fifth argument sets the envelope sender, which is where bounces return to. Without it
the program may use a system user name, and the server refuses that.

### Option B: a small SMTP function, no libraries

This is a single file with no dependencies. It runs on PHP 5.6 and later. It sends one
plain-text message and throws an exception on any failure, so you see errors.

```php
<?php
// smtp_send.php: send one plain-text message through Kipsend on port 587.
function smtp_send($to, $subject, $body, $fromAddress, $fromName)
{
    $host = 'mail.example.com';
    $user = 'legacy-site';
    $pass = getenv('KIPSEND_SMTP_PASSWORD'); // keep it out of the repository

    $ctx = stream_context_create(array('ssl' => array(
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
    )));
    $sock = stream_socket_client("tcp://$host:587", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) throw new Exception("connect failed: $errstr");
    stream_set_timeout($sock, 15);

    // Read one reply (it may span lines like "250-..." then "250 ..."), check its code.
    $expect = function ($code) use ($sock) {
        $line = '';
        do {
            $line = fgets($sock, 1024);
            if ($line === false) throw new Exception('connection closed or timed out');
        } while (isset($line[3]) && $line[3] === '-');
        if ((int) substr($line, 0, 3) !== $code) throw new Exception("expected $code, got: " . trim($line));
    };
    $say = function ($cmd, $code) use ($sock, $expect) {
        fwrite($sock, $cmd . "\r\n");
        $expect($code);
    };

    try {
        $expect(220);
        $say('EHLO app.example.com', 250);
        $say('STARTTLS', 220);
        // Name TLS 1.2 explicitly: PHP 5.6 does not choose it on its own.
        if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT)) {
            throw new Exception('STARTTLS failed');
        }
        $say('EHLO app.example.com', 250);
        $say('AUTH PLAIN ' . base64_encode("\0$user\0$pass"), 235);
        $say("MAIL FROM:<$fromAddress>", 250);
        $say("RCPT TO:<$to>", 250);
        $say('DATA', 354);

        // Strip line breaks from anything a visitor could influence, or they can inject headers.
        $clean = function ($s) { return str_replace(array("\r", "\n"), ' ', $s); };
        $domain = substr(strrchr($fromAddress, '@'), 1);
        $message = 'From: ' . $clean($fromName) . ' <' . $clean($fromAddress) . ">\r\n"
            . 'To: ' . $clean($to) . "\r\n"
            . 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n"
            . 'Date: ' . date('r') . "\r\n"
            . 'Message-ID: <' . md5(uniqid('', true)) . '@' . $domain . ">\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($body));
        $say($message . "\r\n.", 250);
        fwrite($sock, "QUIT\r\n");
    } catch (Exception $e) {
        fclose($sock);
        throw $e;
    }
    fclose($sock);
}

smtp_send('ana@example.net', 'Your order has shipped', 'Your order is on its way.', 'orders@example.com', 'Example Shop');
```

Base64 for the body sidesteps line-length limits and the "a line that starts with a dot"
rule. If you later need HTML or attachments, use the API or build a multipart body. The API
takes attachments only when the operator has turned them on (`KIPSEND_ATTACHMENTS` in
`deploy/env` or `KIPSEND_ENV_FILE`, then the installer again, and on a server that relays
through a provider the Postfix relay lines have to be added again afterwards); the limits are in
[api.md](api.md#attachments).

Three things to know about port 587:

- It sends only as your own domains. The envelope sender (`-f`, or `MAIL FROM`) and the
  `From` header must each be one address at a domain that is added and active. A subdomain
  counts only if you added it. Anything else, an empty envelope sender included, gets
  `5.7.1 This server sends only as the domains added in Kipsend`. Put a sender name that
  holds a comma, `@` or brackets in double quotes.
- Postfix refuses recipients on the do-not-send list at this door too. A refused recipient
  comes back as an SMTP error on `RCPT TO`. Treat it as final and stop sending to that address.
- Mail sent this way skips the API's daily, warm-up and per-recipient limits, and pausing
  a domain or key in Kipsend does not stop it. If you are still warming up a new IP, pace the app yourself, or use the API.

## From a Kip App

A Kip app has two good choices.

**The SMTP transport** suits plain-text system mail such as password resets. In `config.php`:

```php
'mail' => [
    'transport' => 'smtp',
    'host' => 'mail.example.com',
    'port' => 587,
    'tls' => true,                       // STARTTLS, pinned to the host name above
    'username' => 'legacy-site',
    'password' => getenv('KIPSEND_SMTP_PASSWORD') ?: '',
    'from' => 'noreply@example.com',
],
```

That transport sends plain text and cannot set extra headers, so it cannot add an
unsubscribe header. Use it only for mail a person asked for one at a time.

**The JSON API** suits everything else, including any mail that needs HTML or an
unsubscribe link. Full details are in [api.md](api.md).

With curl:

```bash
curl -sS https://mail.example.com/v1/send \
  -H "Authorization: Bearer $KIPSEND_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "from": "Example Shop <orders@example.com>",
    "to": "ana@example.net",
    "subject": "Your order has shipped",
    "text": "Your order is on its way.",
    "unsubscribe": true
  }'
```

From PHP 8.3, using only what ships with PHP:

```php
function kipsend_send(string $to, string $subject, string $text, bool $unsubscribe = false): array
{
    $body = json_encode([
        'from' => 'Example Shop <orders@example.com>',
        'to' => $to,
        'subject' => $subject,
        'text' => $text,
        'unsubscribe' => $unsubscribe,
    ], JSON_THROW_ON_ERROR);

    $ch = curl_init('https://mail.example.com/v1/send');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . getenv('KIPSEND_KEY'), 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $reply = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $data = is_string($reply) ? json_decode($reply, true) : null;
    if ($status !== 202 || !is_array($data)) {
        // Branch on $data['error']['code']; 422 means fix the request, 429 and 503 mean try later.
        throw new RuntimeException("Kipsend answered HTTP $status: " . (string) $reply);
    }
    return $data['messages']; // one entry per recipient, each with an id
}
```

A `202` means queued, not delivered. Keep the message `id` if you want to look up the
outcome later, or subscribe to [webhooks](webhooks.md) and skip polling.

## Unsubscribe Links

Mailbox providers want a one-click unsubscribe on anything that is not strictly
one-to-one account mail. The header is `List-Unsubscribe`, and it works together with
`List-Unsubscribe-Post`.

- **With the API:** send `"unsubscribe": true`. Kipsend adds a signed link and both headers
  for you. When this server delivers the mail itself (not through SES or Azure), it adds a
  `mailto:` address too. When someone uses either one, the address goes on the do-not-send
  list and is skipped from then on. The server needs `KIPSEND_SECRET` set.
  The link keeps working for 30 days after the send. To keep it working longer, the
  operator sets `KIPSEND_UNSUBSCRIBE_DAYS` (see [deploy.md](deploy.md#how-long-unsubscribe-links-work)).
- **With SMTP:** Kipsend does not build the link for you. Your app must add the headers
  itself, pointing at an unsubscribe page it owns, and must keep its own list:

  ```
  List-Unsubscribe: <https://app.example.com/unsubscribe?t=SIGNED-TOKEN>, <mailto:unsubscribe@example.com>
  List-Unsubscribe-Post: List-Unsubscribe=One-Click
  ```

  The page must accept a POST with the body `List-Unsubscribe=One-Click` and unsubscribe
  the person with no further click. Do not unsubscribe on a plain GET: mail scanners open
  links to check them.

Password resets, sign-in codes and receipts do not need these headers. A newsletter does.
If you are unsure, add them.

## Check That It Worked

1. Send to a personal address and open "Show original" in the mail client. You want
   `dkim=pass`, `spf=pass` and `dmarc=pass`.
2. For API sends, open **Messages** in the dashboard or call `GET /v1/messages/{id}`.
3. For SMTP sends, watch `tail -f /var/log/mail.log` on the server. The line for your
   message shows `status=sent` or the receiving server's reason.
