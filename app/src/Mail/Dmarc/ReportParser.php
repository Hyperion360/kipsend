<?php // app/src/Mail/Dmarc/ReportParser.php
namespace App\Mail\Dmarc;

/**
 * Reads a DMARC aggregate report (RFC 7489, appendix C) from untrusted XML.
 * Elements are matched by local name, so reports with and without a namespace
 * both work. A document with a DOCTYPE is refused: a report has no use for one,
 * and it is how entity attacks are carried.
 */
final class ReportParser
{
    private const MAX_RECORDS = 5000;
    private const MAX_COUNT = 100_000_000;

    /** @return array{org_name:string,report_id:string,begin:int,end:int,domain:string,policy:string,rows:list<array{source_ip:string,count:int,disposition:string,dkim:string,spf:string,header_from:string}>}|null */
    public static function parse(string $xml): ?array
    {
        if ($xml === '') return null;
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new \DOMDocument();
            // Never LIBXML_NOENT or LIBXML_DTDLOAD: entities stay unexpanded and nothing is fetched.
            if (!$dom->loadXML($xml, LIBXML_NONET)) return null;
            // Asked of the parsed document because a text search would miss other encodings.
            if ($dom->doctype !== null) return null;
            return $dom->documentElement?->localName === 'feedback' ? self::read($dom->documentElement) : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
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
                'disposition' => self::text($record, 'row', 'policy_evaluated', 'disposition'),
                'dkim' => self::text($record, 'row', 'policy_evaluated', 'dkim'),
                'spf' => self::text($record, 'row', 'policy_evaluated', 'spf'),
                'header_from' => self::text($record, 'identifiers', 'header_from'),
            ];
        }
        return ['org_name' => $org, 'report_id' => $id, 'begin' => (int) $begin, 'end' => (int) $end,
            'domain' => $domain, 'policy' => self::text($feedback, 'policy_published', 'p'), 'rows' => $rows];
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
