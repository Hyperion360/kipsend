<?php // app/src/Mail/MessageBuilder.php
namespace App\Mail;

/**
 * Builds one RFC 5322 message: multipart/alternative when both text and HTML
 * are given, quoted-printable UTF-8 bodies, RFC 2047 encoded subject and names.
 * Attachments wrap that body in multipart/mixed.
 * Every header value is checked for CR and LF so input can never inject a header.
 * The same input always builds the same bytes.
 * Needs no extension beyond core PHP.
 */
final class MessageBuilder
{
    /** Extra headers a caller may set. Everything else is refused. */
    private const ALLOWED_HEADERS = ['list-unsubscribe', 'list-unsubscribe-post', 'list-id', 'precedence', 'auto-submitted', 'references', 'in-reply-to'];

    /** Longest custom header value; keeps the line (name included) under the 998-byte limit. */
    private const MAX_HEADER_BYTES = 900;

    /**
     * @param array{from_email:string,from_name:?string,to:string,subject:string,text:?string,html:?string,reply_to:?string,headers:array<string,string>,message_id:string,date:int,feedback_id:string,unsubscribe?:array{url:string,mailto:?string},extra?:array<string,string>,attachments?:list<array{filename:string,content_type:string,content:string}>} $m
     */
    public static function build(array $m): string
    {
        $h = [
            'Date' => gmdate('D, d M Y H:i:s', $m['date']) . ' +0000',
            'From' => self::address($m['from_email'], $m['from_name']),
            'To' => self::address($m['to'], null),
            'Subject' => self::encodeWords($m['subject']),
            'Message-ID' => '<' . $m['message_id'] . '>',
            'MIME-Version' => '1.0',
        ];
        if ($m['reply_to'] !== null && $m['reply_to'] !== '') $h['Reply-To'] = self::address($m['reply_to'], null);
        foreach ($m['headers'] as $name => $value) {
            $key = strtolower($name);
            if (!in_array($key, self::ALLOWED_HEADERS, true)) throw new ApiError(422, 'header_not_allowed', "Header '$name' is not allowed.");
            self::guard($value);
            if (strlen($value) > self::MAX_HEADER_BYTES) throw new ApiError(422, 'header_too_long', 'A header value is limited to ' . self::MAX_HEADER_BYTES . ' bytes.');
            $h[self::canonical($name)] = $value;
        }
        // The flag, not the caller, owns these two headers when it is set (RFC 8058 one-click).
        if (isset($m['unsubscribe'])) {
            $mailto = $m['unsubscribe']['mailto'] ?? null;
            $h['List-Unsubscribe'] = '<' . $m['unsubscribe']['url'] . '>' . ($mailto === null ? '' : ', <mailto:' . $mailto . '>');
            $h['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
            // Only this line is new here: the others were checked as built, and encoded names fold with CRLF.
            self::guard($h['List-Unsubscribe']);
        }
        // Set last and never from input, so a caller cannot override it.
        $h['Feedback-ID'] = $m['feedback_id'];
        // Server-set headers (relay mode), never caller input: they skip ALLOWED_HEADERS but not the line-break guard.
        foreach ($m['extra'] ?? [] as $name => $value) {
            self::guard($name . $value);
            $h[$name] = $value;
        }

        $text = $m['text'];
        $html = $m['html'];
        if ($text !== null && $html !== null) {
            $b = self::boundary('alternative', $m['message_id']);
            $content = ['Content-Type' => "multipart/alternative; boundary=\"$b\""];
            $body = "--$b\r\n" . self::part('text/plain', $text)
                  . "--$b\r\n" . self::part('text/html', $html)
                  . "--$b--\r\n";
        } else {
            $content = [
                'Content-Type' => ($html !== null ? 'text/html' : 'text/plain') . '; charset=UTF-8',
                'Content-Transfer-Encoding' => 'quoted-printable',
            ];
            $body = self::qp($html ?? $text ?? '');
        }
        $attachments = $m['attachments'] ?? [];
        if ($attachments !== []) {
            $mixed = self::boundary('mixed', $m['message_id']);
            // The CRLF after the body belongs to the next delimiter.
            $body = "--$mixed\r\n" . self::headers($content) . "\r\n" . $body . "\r\n";
            foreach ($attachments as $a) $body .= "--$mixed\r\n" . self::attachment($a);
            $body .= "--$mixed--\r\n";
            $content = ['Content-Type' => "multipart/mixed; boundary=\"$mixed\""];
        }
        return self::headers(array_merge($h, $content)) . "\r\n" . $body;
    }

    /**
     * Derived from the Message-ID rather than drawn at random, so a rebuild matches.
     * The id holds a random part chosen after the caller's content, which therefore
     * cannot contain the boundary on purpose.
     */
    private static function boundary(string $kind, string $messageId): string
    {
        return '=_ks_' . substr(hash('sha256', "$kind $messageId"), 0, 24);
    }

    /**
     * One base64 part. A name outside printable ASCII goes in filename* (RFC 2231),
     * with an ASCII stand-in in filename for readers that ignore it.
     *
     * @param array{filename:string,content_type:string,content:string} $a
     */
    private static function attachment(array $a): string
    {
        $name = $a['filename'];
        self::guard($name);
        self::guard($a['content_type']);
        $ascii = preg_match('/^[\x20-\x7e]*$/D', $name) === 1;
        $plain = $ascii ? $name : (string) preg_replace('/[^\x20-\x7e]/u', '_', $name);
        $disposition = 'attachment; filename="' . addcslashes($plain, '"\\') . '"';
        // Folded before filename*, which percent-encoding can make three times the name's length.
        if (!$ascii) $disposition .= ";\r\n filename*=UTF-8''" . rawurlencode($name);
        return self::headers([
            'Content-Type' => $a['content_type'],
            'Content-Transfer-Encoding' => 'base64',
            'Content-Disposition' => $disposition,
        ]) . "\r\n" . chunk_split(base64_encode($a['content']));
    }

    /**
     * Feedback-ID: key:domain:campaign:sender. Mailbox providers group
     * complaint reports by these fields, so each is cut to [A-Za-z0-9._-]
     * and 64 characters.
     */
    public static function feedbackId(int|string $keyId, string $domain): string
    {
        $clean = fn(string $v): string => substr(preg_replace('/[^A-Za-z0-9._-]/', '-', $v) ?? '', 0, 64);
        return implode(':', [$clean((string) $keyId), $clean($domain), 'transactional', 'kipsend']);
    }

    public static function guard(string $value): void
    {
        if (preg_match('/[\r\n\0]/', $value) === 1) throw new ApiError(422, 'invalid_header', 'Header values cannot contain line breaks.');
    }

    private static function part(string $type, string $body): string
    {
        return "Content-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . self::qp($body) . "\r\n";
    }

    private static function qp(string $s): string
    {
        // The encoder reads CRLF as a line break and a lone LF as a byte to escape, so hand it CRLF.
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        return quoted_printable_encode(str_replace("\n", "\r\n", $s));
    }

    private static function address(string $email, ?string $name): string
    {
        self::guard($email);
        if ($name === null || trim($name) === '') return $email;
        self::guard($name);
        $n = preg_match('/^[\x20-\x7e]*$/', $name) === 1
            ? '"' . addcslashes($name, '"\\') . '"'
            : self::encodeWords($name);
        return "$n <$email>";
    }

    /** RFC 2047 B-encoding for non-ASCII text, split so no encoded word passes 75 characters. */
    public static function encodeWords(string $s): string
    {
        self::guard($s);
        if (preg_match('/^[\x20-\x7e]*$/', $s) === 1) return $s;
        $words = [];
        $chunk = '';
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if (strlen($chunk) + strlen($ch) > 36) { $words[] = $chunk; $chunk = ''; }
            $chunk .= $ch;
        }
        if ($chunk !== '') $words[] = $chunk;
        return implode("\r\n ", array_map(fn($w) => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
    }

    /** One spelling per header name, so a caller's casing never adds a second copy of a header. */
    public static function canonical(string $name): string
    {
        return implode('-', array_map('ucfirst', explode('-', strtolower($name))));
    }

    /** @param array<string,string> $h */
    private static function headers(array $h): string
    {
        $out = '';
        foreach ($h as $k => $v) $out .= "$k: $v\r\n";
        return $out;
    }
}
