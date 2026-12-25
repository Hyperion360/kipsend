<?php // app/src/Mail/Dmarc/ReportParser.php
namespace App\Mail\Dmarc;

/**
 * Reads a DMARC aggregate report (RFC 7489, appendix C) from untrusted XML.
 * Elements are matched by local name, so reports with and without a namespace
 * both work. A document with a DOCTYPE is refused: a report has no use for one,
 * and it is how entity attacks are carried.
 *
 * The parser's time and memory grow badly with some inputs, and its memory is
 * outside PHP's memory_limit, so the text is bounded by affordable() first.
 */
final class ReportParser
{
    private const MAX_RECORDS = 5000;
    private const MAX_COUNT = 100_000_000;
    /**
     * Most occurrences in one document: they bound elements, attributes, entity references and
     * namespace declarations (each name in the document may be looked up against all of those).
     */
    private const MAX_COUNTS = ['<' => 500_000, '=' => 20_000, '&' => 10_000, 'xmlns' => 1_000];
    private const MAX_COMMENT_DASH_PAIRS = 1_000;
    private const ENCODINGS = ['utf-8', 'utf8', 'utf-16', 'utf-16le', 'utf-16be', 'us-ascii', 'iso-8859-1', 'iso-8859-15', 'windows-1252'];

    /** @return array{org_name:string,report_id:string,begin:int,end:int,domain:string,policy:string,rows:list<array{source_ip:string,count:int,disposition:string,dkim:string,spf:string,header_from:string}>}|null */
    public static function parse(string $xml): ?array
    {
        if (!self::affordable($xml)) return null;
        // Errors are dropped, not collected: a hostile document has millions of them.
        $previous = libxml_use_internal_errors(false);
        try {
            $dom = new \DOMDocument();
            if (!self::load($dom, $xml)) return null;
            // Asked of the parsed document because a text search would miss other encodings.
            if ($dom->doctype !== null) return null;
            return $dom->documentElement?->localName === 'feedback' ? self::read($dom->documentElement) : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Some PHP warnings get past both libxml flags, and they quote the sender's text, so they are dropped too. */
    private static function load(\DOMDocument $dom, string $xml): bool
    {
        set_error_handler(static fn(): bool => true);
        try {
            // Never LIBXML_NOENT or LIBXML_DTDLOAD: entities stay unexpanded and nothing is fetched.
            return $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            restore_error_handler();
        }
    }

    /** A linear look at the raw text, before the parser is given any of it. */
    private static function affordable(string $xml): bool
    {
        // Only starts whose bytes can be inspected below. This also refuses an empty string.
        if (preg_match('/^(?:[ \t\r\n]*<|\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)/', $xml) !== 1) return false;
        // For inspection only: without its NUL bytes, UTF-16 shows the same ASCII markup as the rest.
        $text = str_replace("\0", '', $xml);
        $text = preg_replace('/^(?:\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)/', '', $text);
        $markup = ltrim($text, " \t\r\n");
        if (!str_starts_with($markup, '<')) return false;
        // A declaration counts only at the very start, so after whitespace there must be none.
        if ($markup !== $text && preg_match('/^<\?xml[ \t\r\n]/', $markup) === 1) return false;
        if (!self::knownEncoding($text)) return false;
        foreach (self::MAX_COUNTS as $needle => $max) {
            if (substr_count($text, $needle) > $max) return false;
        }
        // A DOCTYPE opens a second grammar with its own slow paths, so it never reaches the parser.
        return !str_contains($text, '<!DOCTYPE') && self::commentDashPairs($text) <= self::MAX_COMMENT_DASH_PAIRS;
    }

    /**
     * Another encoding (UTF-7, say) could spell markup in bytes the counts do not see. The whole
     * declaration has to have the standard form, so nothing in it can be read two ways.
     */
    private static function knownEncoding(string $text): bool
    {
        if (preg_match('/^<\?xml[ \t\r\n]/', $text) !== 1) return true;
        $s = '[ \t\r\n]';
        $eq = "$s*=$s*";
        $declaration = "/^<\\?xml$s+version$eq(?:\"1\\.\\d\"|'1\\.\\d')(?:$s+encoding$eq([\"'])([A-Za-z0-9._-]+)\\1)?"
            . "(?:$s+standalone$eq(?:\"(?:yes|no)\"|'(?:yes|no)'))?$s*\\?>/";
        if (preg_match($declaration, $text, $m) !== 1) return false;
        return !isset($m[2]) || in_array(strtolower($m[2]), self::ENCODINGS, true);
    }

    /**
     * "--" is an error inside a comment, and each one costs the parser as much as the comment is
     * long. Counted only there, because domain names (xn--) hold it too. Every "<!--" is looked
     * at, so a false one inside CDATA cannot hide the real one behind it.
     */
    private static function commentDashPairs(string $text): int
    {
        $pairs = 0;
        $end = 0;
        for ($at = strpos($text, '<!--'); $at !== false; $at = strpos($text, '<!--', $at + 4)) {
            if ($at + 4 <= $end) continue; // ends where the last one did, already counted
            $end = strpos($text, '-->', $at + 4);
            if ($end === false) $end = strlen($text);
            $pairs += substr_count($text, '--', $at + 4, $end - $at - 4);
        }
        return $pairs;
    }

    private static function read(\DOMElement $feedback): ?array
    {
        $org = self::text($feedback, 'report_metadata', 'org_name');
        $id = self::text($feedback, 'report_metadata', 'report_id');
        $begin = self::text($feedback, 'report_metadata', 'date_range', 'begin');
        $end = self::text($feedback, 'report_metadata', 'date_range', 'end');
        $domain = rtrim(strtolower(self::text($feedback, 'policy_published', 'domain')), '.');
        if ($org === '' || $id === '' || $domain === '') return null;
        if (preg_match('/^\d{1,10}\z/', $begin) !== 1 || preg_match('/^\d{1,10}\z/', $end) !== 1) return null;

        $rows = [];
        $records = 0;
        foreach (self::children($feedback, 'record') as $record) {
            if (++$records > self::MAX_RECORDS) return null;
            $ip = self::text($record, 'row', 'source_ip');
            $count = self::text($record, 'row', 'count');
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) continue;
            if (preg_match('/^\d+\z/', $count) !== 1 || (int) $count > self::MAX_COUNT) continue;
            $rows[] = [
                'source_ip' => $ip,
                'count' => (int) $count,
                'disposition' => self::verdict($record, 'disposition'),
                'dkim' => self::verdict($record, 'dkim'),
                'spf' => self::verdict($record, 'spf'),
                'header_from' => self::text($record, 'identifiers', 'header_from'),
            ];
        }
        return ['org_name' => $org, 'report_id' => $id, 'begin' => (int) $begin, 'end' => (int) $end,
            'domain' => $domain, 'policy' => self::text($feedback, 'policy_published', 'p'), 'rows' => $rows];
    }

    /** A result word such as "quarantine". Cut short: these are stored once per row, and rows fill the disk. */
    private static function verdict(\DOMElement $record, string $name): string
    {
        return mb_strcut(self::text($record, 'row', 'policy_evaluated', $name), 0, 16, 'UTF-8');
    }

    /** @return \Generator<\DOMElement> */
    private static function children(\DOMElement $parent, string $name): \Generator
    {
        for ($node = $parent->firstElementChild; $node !== null; $node = $node->nextElementSibling) {
            if ($node->localName === $name) yield $node;
        }
    }

    /** Text of the first element at this path, trimmed and cut to 255 bytes on a character boundary; '' if absent. */
    private static function text(\DOMElement $from, string ...$path): string
    {
        foreach ($path as $name) {
            $from = self::children($from, $name)->current();
            if ($from === null) return '';
        }
        return mb_strcut(trim($from->textContent), 0, 255, 'UTF-8');
    }
}
