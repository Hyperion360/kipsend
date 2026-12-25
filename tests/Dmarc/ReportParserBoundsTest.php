<?php // tests/Dmarc/ReportParserBoundsTest.php
namespace App\Tests\Dmarc;
use App\Mail\Dmarc\ReportParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A small mail can hold a document that is very costly to parse. These pin the limits. */
final class ReportParserBoundsTest extends TestCase
{
    private const DECL = '<?xml version="1.0" encoding="UTF-8"?>';

    private static function body(string $extra = '', string $record = '', string $headerFrom = 'example.com'): string
    {
        return '<feedback><report_metadata><org_name>Receiver Inc</org_name><report_id>r1</report_id>'
            . '<date_range><begin>1793836800</begin><end>1793923199</end></date_range></report_metadata>'
            . '<policy_published><domain>example.com</domain><p>none</p></policy_published>'
            . ($record !== '' ? $record : '<record><row><source_ip>192.0.2.1</source_ip><count>1</count></row><identifiers><header_from>' . $headerFrom . '</header_from></identifiers></record>')
            . $extra . '</feedback>';
    }

    /** @return array<string,array{string,int,int}> what to add, the limit, how many the plain report already has */
    public static function limits(): array
    {
        $plain = self::DECL . self::body();
        return [
            'elements' => ['<a/>', 500_000, substr_count($plain, '<')],
            'ampersands' => ['&amp;', 10_000, 0],
        ];
    }

    #[DataProvider('limits')]
    public function test_a_document_is_read_up_to_the_limit_and_refused_past_it(string $unit, int $limit, int $have): void
    {
        $this->assertNotNull(ReportParser::parse(self::DECL . self::body(str_repeat($unit, $limit - $have))));
        $this->assertNull(ReportParser::parse(self::DECL . self::body(str_repeat($unit, $limit - $have + 1))));
    }

    public function test_an_attribute_flood_is_refused(): void
    {
        $element = static function (int $n): string {
            $attributes = '';
            for ($i = 0; $i < $n; $i++) $attributes .= " a$i=''";
            return "<x$attributes/>";
        };
        $have = substr_count(self::DECL . self::body(), '=');
        $this->assertNotNull(ReportParser::parse(self::DECL . self::body($element(1000 - $have))));
        $this->assertNull(ReportParser::parse(self::DECL . self::body($element(1001 - $have))));
        $this->assertNull(ReportParser::parse(self::DECL . self::body($element(160_000))));
    }

    public function test_double_hyphens_in_comments_are_limited(): void
    {
        $this->assertNotNull(ReportParser::parse(self::DECL . self::body('<!-- made by a receiver -->')));
        $flood = str_repeat('--x', 1001);
        $this->assertNull(ReportParser::parse(self::DECL . self::body("<!--$flood-->")));
        // A comment opener inside CDATA must not hide the comment that follows it.
        $this->assertNull(ReportParser::parse(self::DECL . self::body("<![CDATA[<!--]]><!-->$flood-->")));
        // Never closed: everything after it counts.
        $this->assertNull(ReportParser::parse(self::DECL . self::body("<!--$flood")));
    }

    public function test_hyphens_outside_comments_do_not_count(): void
    {
        $report = ReportParser::parse(self::DECL . self::body('<!-- note -->' . str_repeat('<a>xn--p1ai</a>', 5000), headerFrom: 'xn--e1afmkfd.xn--p1ai'));
        $this->assertSame('xn--e1afmkfd.xn--p1ai', $report['rows'][0]['header_from']);
    }

    /** @return array<string,array{string}> */
    public static function refusedStarts(): array
    {
        return [
            'UTF-7' => ['<?xml version="1.0" encoding="UTF-7"?>'],
            'single quotes' => ["<?xml version='1.0' encoding='utf-7'?>"],
            'spaces around =' => ["<?xml version = \"1.0\" encoding \n\t= \r\n 'UTF-7' ?>"],
            'an end mark inside the version' => ['<?xml version="1.0?>" encoding="UTF-7"?>'],
            'another encoding' => ['<?xml version="1.0" encoding="Shift_JIS"?>'],
            'UTF-8 BOM then UTF-7' => ["\xEF\xBB\xBF" . '<?xml version="1.0" encoding="UTF-7"?>'],
            'leading space' => [' <?xml version="1.0"?>'],
            'two BOMs' => ["\xEF\xBB\xBF\xEF\xBB\xBF" . self::DECL],
        ];
    }

    #[DataProvider('refusedStarts')]
    public function test_an_encoding_that_could_hide_the_counted_characters_is_refused(string $start): void
    {
        $this->assertNull(ReportParser::parse($start . self::body()));
    }

    public function test_utf7_markup_is_not_decoded(): void
    {
        // "+ADw-" is "<" in UTF-7: none of it shows up in a count of bytes.
        $hidden = str_replace(['<', '>'], ['+ADw-', '+AD4-'], self::body());
        $this->assertNull(ReportParser::parse('<?xml version="1.0" encoding="UTF-7"?>' . $hidden));
    }

    /** @return array<string,array{string}> */
    public static function acceptedDocuments(): array
    {
        $body = self::body();
        $utf16 = static fn(string $bom, string $to) => $bom . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . $body, $to, 'UTF-8');
        $declared = static fn(string $name) => "<?xml version=\"1.0\" encoding=\"$name\" standalone=\"yes\" ?>\n" . $body;
        return [
            'no declaration' => [$body],
            'no encoding' => ["<?xml version='1.0'?>" . $body],
            'lower case' => [$declared('utf-8')],
            'US-ASCII' => [$declared('us-ascii')],
            'ISO-8859-1' => [$declared('ISO-8859-1')],
            'Windows-1252' => [$declared('windows-1252')],
            'UTF-8 BOM' => ["\xEF\xBB\xBF" . self::DECL . $body],
            'UTF-16LE' => [$utf16("\xFF\xFE", 'UTF-16LE')],
            'UTF-16BE' => [$utf16("\xFE\xFF", 'UTF-16BE')],
        ];
    }

    #[DataProvider('acceptedDocuments')]
    public function test_the_usual_encodings_are_read(string $xml): void
    {
        $this->assertSame('Receiver Inc', ReportParser::parse($xml)['org_name'] ?? null);
    }

    /** @return array<string,array{string}> a PHP expression that builds the document */
    public static function floods(): array
    {
        return [
            'undefined entities' => ["'<feedback>' . str_repeat('&x;', 3300000)"],
            'undeclared prefixes' => ["'<feedback>' . str_repeat('<a:b/>', 400000) . '</feedback>'"],
            'CDATA end marks' => ["'<feedback>' . str_repeat(']]>', 1000000) . '</feedback>'"],
            'invalid bytes' => ["'<feedback>' . str_repeat(\"\\x01\\xff\", 1000000) . '</feedback>'"],
            'DTD parameter references' => ["'<!DOCTYPE feedback [' . str_repeat('%x;', 1000000) . ']><feedback/>'"],
        ];
    }

    /** Run apart, with little memory, so that an error list growing with the input is fatal. */
    #[DataProvider('floods')]
    public function test_a_flood_of_errors_costs_little_memory_and_prints_nothing(string $build): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $code = "require $autoload; \$x = $build; App\\Mail\\Dmarc\\ReportParser::parse(\$x); echo 'done';";
        exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=48M -d display_errors=1 -d error_reporting=-1 -r ' . escapeshellarg($code) . ' 2>&1', $out, $status);
        $this->assertSame([0, 'done'], [$status, implode("\n", $out)]);
    }
}
