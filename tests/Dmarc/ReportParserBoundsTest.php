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
        $this->assertNotNull(ReportParser::parse(self::DECL . self::body($element(20_000 - $have))));
        $this->assertNull(ReportParser::parse(self::DECL . self::body($element(20_001 - $have))));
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
            'a declaration after leading space' => [' <?xml version="1.0"?>'],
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
            'UTF8' => [$declared('UTF8')],
            'ISO-8859-15' => [$declared('ISO-8859-15')],
            'leading whitespace' => [" \r\n\t" . $body],
            'UTF-8 BOM, then whitespace' => ["\xEF\xBB\xBF\n" . $body],
            'declared UTF-16LE' => ["\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16LE"?>' . $body, 'UTF-16LE', 'UTF-8')],
            'declared UTF-16BE' => ["\xFE\xFF" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16BE"?>' . $body, 'UTF-16BE', 'UTF-8')],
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

    public function test_the_limits_apply_to_every_accepted_start(): void
    {
        $flood = self::body(str_repeat('&amp;', 10_001));
        $this->assertNull(ReportParser::parse(" \n" . $flood));
        $this->assertNull(ReportParser::parse('<?xml version="1.0" encoding="UTF8"?>' . $flood));
        $this->assertNull(ReportParser::parse("\xFF\xFE" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16LE"?>' . $flood, 'UTF-16LE', 'UTF-8')));
    }

    public function test_a_full_report_with_an_equals_sign_in_every_record_is_read(): void
    {
        $record = '<record><row><source_ip>192.0.2.1</source_ip><count>1</count><policy_evaluated><disposition>none</disposition>'
            . '<dkim>fail</dkim><spf>fail</spf><reason><type>local_policy</type><comment>arc=pass</comment></reason></policy_evaluated></row>'
            . '<identifiers><header_from>example.com</header_from></identifiers></record>';
        $report = ReportParser::parse(self::DECL . self::body(record: str_repeat($record, 5000)));
        $this->assertCount(5000, $report['rows'] ?? []);
    }

    public function test_namespace_declarations_are_limited(): void
    {
        $declare = static function (int $n): string {
            $attributes = '';
            for ($i = 0; $i < $n; $i++) $attributes .= " xmlns:p$i='u$i'";
            return "<x$attributes/>";
        };
        $this->assertNotNull(ReportParser::parse(self::DECL . self::body($declare(1000))));
        $this->assertNull(ReportParser::parse(self::DECL . self::body($declare(1001))));
    }

    /** @return array<string,array{string}> documents on which the parser raises a PHP warning */
    public static function noisy(): array
    {
        $ids = '';
        $long = str_repeat('i', 18_000);
        for ($i = 0; $i < 999; $i++) $ids .= "<a xml:id=\"$long\"/>";
        $utf16 = mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?>' . self::body('<a>QQ</a>'), 'UTF-16LE', 'UTF-8');
        return [
            'a high byte in US-ASCII' => ['<?xml version="1.0" encoding="US-ASCII"?>' . self::body("<a>\xE9</a>")],
            'a lone surrogate in UTF-16' => ["\xFF\xFE" . str_replace("Q\0Q\0", "\x00\xD8Q\0", $utf16)],
            'a numeric xml:id' => [self::DECL . self::body('<a xml:id="1"/>')],
            'repeated long xml:id values' => [self::DECL . self::body($ids)],
        ];
    }

    #[DataProvider('noisy')]
    public function test_the_parser_emits_nothing(string $xml): void
    {
        $seen = [];
        set_error_handler(static function (int $no, string $message) use (&$seen): bool {
            $seen[] = substr($message, 0, 200);
            return true;
        });
        try {
            ReportParser::parse($xml);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $seen);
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
