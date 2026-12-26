<?php // app/src/Mail/Content/PhraseListScorer.php
namespace App\Mail\Content;

/**
 * A generic scorer driven by a JSON phrase list you supply (no phrases ship with Kipsend):
 *   {"categories": {"urgency": ["act now"], "money": ["cash bonus"]}}
 *
 * Raw penalty: one point per match, subject matches count twice, plus 20 when the money
 * or shady category matched and plus 10 when urgency or overpromise matched.
 * Score = 100 - clamp(raw, 0, 100). Rating: raw above 20 Poor, above 5 Okay, else Great.
 */
final class PhraseListScorer implements ContentScorer
{
    /** Longest body scanned, so one huge message cannot stall a send. */
    private const MAX_SCAN_BYTES = 200000;

    /** @var array<string,list<string>> category => compiled regexes (phrase kept for reporting) */
    private array $rules = [];
    /** @var array<string,string> regex => phrase */
    private array $phraseOf = [];
    private bool $ready = false;
    private \Closure $warn;

    /** @param array<string,mixed> $config the 'kipsend' config section; needs spam_phrases_file */
    public function __construct(array $config = [], ?\Closure $warn = null)
    {
        $this->warn = $warn ?? static function (string $m): void { error_log($m); };
        $this->load((string) ($config['spam_phrases_file'] ?? ''));
    }

    public function score(string $subject, ?string $text, ?string $html): ?ContentScore
    {
        if (!$this->ready) return null;
        $body = $text !== null ? $text : self::plain((string) $html);
        $counts = [];
        $subjectHits = 0;
        $flagged = [];
        foreach ([[self::clip($subject), true], [self::clip($body), false]] as [$haystack, $isSubject]) {
            foreach ($this->rules as $category => $regexes) {
                foreach ($regexes as $re) {
                    $n = preg_match_all($re, $haystack);
                    if (!$n) continue;
                    $counts[$category] = ($counts[$category] ?? 0) + $n;
                    if ($isSubject) $subjectHits += $n;
                    $flagged[$this->phraseOf[$re]] = true;
                }
            }
        }
        $raw = array_sum($counts) + $subjectHits;
        if (isset($counts['money']) || isset($counts['shady'])) $raw += 20;
        if (isset($counts['urgency']) || isset($counts['overpromise'])) $raw += 10;
        $rating = $raw > 20 ? ContentScore::POOR : ($raw > 5 ? ContentScore::OKAY : ContentScore::GREAT);
        return new ContentScore(100 - max(0, min(100, $raw)), $rating, $counts, array_keys($flagged));
    }

    /** Markup removed so tags and attributes are never matched, entities decoded, whitespace folded. */
    public static function plain(string $html): string
    {
        // An unclosed block runs to the end, as in a browser. Without that branch every opener rescans the whole rest.
        $html = preg_replace('~<(script|style)\b[^>]*>(?:.*?</\1\s*>|.*\z)~is', ' ', $html) ?? $html;
        $html = preg_replace('~<[^>]*>~', ' ', $html) ?? $html;
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $html) ?? $html);
    }

    private static function clip(string $s): string
    {
        return strlen($s) > self::MAX_SCAN_BYTES ? (mb_strcut($s, 0, self::MAX_SCAN_BYTES, 'UTF-8')) : $s;
    }

    private function load(string $path): void
    {
        $json = $path === '' || !is_file($path) || !is_readable($path) ? false : @file_get_contents($path);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || !is_array($data['categories'] ?? null)) {
            ($this->warn)('Kipsend content scoring is off: the phrase list is missing, unreadable or not valid JSON with a "categories" object.');
            return;
        }
        foreach ($data['categories'] as $category => $phrases) {
            if (!is_array($phrases)) continue;
            foreach ($phrases as $phrase) {
                $phrase = is_string($phrase) ? trim($phrase) : '';
                if ($phrase === '') continue;
                // Word boundaries on both ends, so "act" never fires inside "react".
                // Runs of spaces or line breaks inside a phrase match any whitespace run.
                $body = implode('\s+', array_map(fn (string $w) => preg_quote($w, '/'), preg_split('/\s+/u', $phrase) ?: [$phrase]));
                $re = '/(?<![\p{L}\p{N}_])' . $body . '(?![\p{L}\p{N}_])/iu';
                $this->rules[strtolower((string) $category)][] = $re;
                $this->phraseOf[$re] = $phrase;
            }
        }
        $this->ready = true;
    }
}
