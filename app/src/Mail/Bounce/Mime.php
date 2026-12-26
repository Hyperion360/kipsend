<?php // app/src/Mail/Bounce/Mime.php
namespace App\Mail\Bounce;

/**
 * Just enough RFC 822 and MIME reading for delivery reports: split headers
 * from body, unfold, read parameters, walk multipart trees. Lenient on
 * purpose: reports come from every kind of server, and bad input must yield
 * "nothing found", never an exception.
 */
final class Mime
{
    private const MAX_DEPTH = 6;
    /** Parts read per message, all levels together; a real report has a handful. Stops boundary-line bombs. */
    private const MAX_PARTS = 100;
    /** Header bytes read per block, and from all parts together. Past this, millions of made-up names or parameters exhaust the pipe script's memory. */
    private const MAX_HEADER_BYTES = 262_144;

    /**
     * @param int $allowance header bytes still readable; leaves() shares one across all the parts of a message
     * @return array{headers: array<string,list<string>>, body: string} header names lowercased
     */
    public static function parse(string $raw, int &$allowance = self::MAX_HEADER_BYTES): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        if (str_starts_with($raw, "\n")) return ['headers' => [], 'body' => substr($raw, 1)];
        $cut = strpos($raw, "\n\n");
        $head = substr($raw, 0, min($cut === false ? strlen($raw) : $cut, $allowance));
        $allowance -= strlen($head);
        $body = $cut === false ? '' : substr($raw, $cut + 2);
        return ['headers' => self::headers($head), 'body' => $body];
    }

    /** @return array<string,list<string>> */
    public static function headers(string $block): array
    {
        $out = [];
        if (strlen($block) > self::MAX_HEADER_BYTES) $block = substr($block, 0, self::MAX_HEADER_BYTES);
        $block = preg_replace("/\n[ \t]+/", ' ', str_replace("\r", '', $block)) ?? '';
        foreach (explode("\n", $block) as $line) {
            if (preg_match('/^([A-Za-z0-9!#$%&\'*+.^_`|~-]+):[ \t]*(.*)$/', $line, $m) === 1) $out[strtolower($m[1])][] = trim($m[2]);
        }
        return $out;
    }

    /** @param array<string,list<string>> $h */
    public static function first(array $h, string $name): ?string
    {
        return $h[strtolower($name)][0] ?? null;
    }

    /** @return array{type:string, params:array<string,string>} lowercased type, parameters keyed lowercase */
    public static function contentType(?string $value): array
    {
        $parts = explode(';', $value ?? 'text/plain');
        $type = strtolower(trim(array_shift($parts)));
        $params = [];
        foreach ($parts as $p) {
            if (preg_match('/^\s*([\w.-]+)\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^\s;]*))\s*$/s', $p, $m) === 1) {
                $params[strtolower($m[1])] = isset($m[3]) && $m[3] !== '' ? $m[3] : stripcslashes($m[2]);
            }
        }
        return ['type' => $type === '' ? 'text/plain' : $type, 'params' => $params];
    }

    /**
     * Every leaf part of a message, depth first, with its body already
     * transfer-decoded. A message/* part is a leaf whose body is the inner
     * message text.
     *
     * @param array{headers: array<string,list<string>>, body: string} $msg
     * @return list<array{type:string, params:array<string,string>, headers:array<string,list<string>>, body:string}>
     */
    public static function leaves(array $msg, int $depth = 0): array
    {
        $budget = self::MAX_PARTS;
        $headerBytes = self::MAX_HEADER_BYTES;
        return self::walk($msg, $depth, $budget, $headerBytes);
    }

    /** @return list<array{type:string, params:array<string,string>, headers:array<string,list<string>>, body:string}> */
    private static function walk(array $msg, int $depth, int &$budget, int &$headerBytes): array
    {
        $ct = self::contentType(self::first($msg['headers'], 'content-type'));
        if (str_starts_with($ct['type'], 'multipart/') && isset($ct['params']['boundary']) && $depth < self::MAX_DEPTH) {
            $out = [];
            foreach (self::split($msg['body'], $ct['params']['boundary'], $budget) as $part) {
                $budget--;
                array_push($out, ...self::walk(self::parse($part, $headerBytes), $depth + 1, $budget, $headerBytes));
            }
            return $out;
        }
        return [['type' => $ct['type'], 'params' => $ct['params'], 'headers' => $msg['headers'], 'body' => self::decode($msg)]];
    }

    /** @return list<string> raw parts between the boundary lines */
    private static function split(string $body, string $boundary, int $limit): array
    {
        $parts = [];
        $current = null;
        // Built once: a boundary can be as long as a header block, and a message millions of lines.
        $open = '--' . $boundary;
        $close = $open . '--';
        // Walked in place: explode() costs 16 bytes a line, and a message can be millions of empty lines.
        for ($at = 0, $end = strlen($body); $at <= $end; $at = $next + 1) {
            $next = strpos($body, "\n", $at);
            if ($next === false) $next = $end;
            $line = substr($body, $at, $next - $at);
            $l = rtrim($line);
            if ($l === $open) {
                if ($current !== null) $parts[] = $current;
                if (count($parts) >= $limit) { $current = null; break; }
                $current = '';
            } elseif ($l === $close) {
                if ($current !== null) $parts[] = $current;
                $current = null;
                break;
            } elseif ($current !== null) {
                $current .= $line . "\n";
            }
        }
        if ($current !== null) $parts[] = $current;
        return array_map(fn($p) => preg_replace('/\n$/', '', $p) ?? $p, $parts);
    }

    /** @param array{headers: array<string,list<string>>, body: string} $msg */
    private static function decode(array $msg): string
    {
        return match (strtolower(self::first($msg['headers'], 'content-transfer-encoding') ?? '')) {
            'base64' => (string) base64_decode($msg['body'], false),
            'quoted-printable' => quoted_printable_decode($msg['body']),
            default => $msg['body'],
        };
    }
}
