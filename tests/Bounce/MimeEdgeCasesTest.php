<?php // tests/Bounce/MimeEdgeCasesTest.php
namespace App\Tests\Bounce;

use App\Mail\Bounce\Mime;
use PHPUnit\Framework\TestCase;

/** Bad, odd and hostile messages must read as "nothing found", never as an exception. */
final class MimeEdgeCasesTest extends TestCase
{
    private function nest(int $levels): string
    {
        $raw = "Content-Type: text/plain\n\ninner";
        for ($i = $levels; $i >= 1; $i--) {
            $raw = "Content-Type: multipart/mixed; boundary=b$i\n\n--b$i\n$raw\n--b$i--\n";
        }
        return $raw;
    }

    /** The pipe script has 256 MB for everything, so the worst message has to parse in half of that. */
    public function test_millions_of_empty_lines_in_nested_parts_parse_in_bounded_memory(): void
    {
        $code = 'require $argv[1]; $raw = "Content-Type: text/plain\n\n" . str_repeat("\n", 5_000_000); '
            . 'for ($i = 6; $i > 0; $i--) $raw = "Content-Type: multipart/mixed; boundary=b$i\n\n--b$i\n$raw\n--b$i--\n"; '
            . 'App\Mail\Bounce\Mime::leaves(App\Mail\Bounce\Mime::parse($raw)); echo "parsed";';
        $cmd = [PHP_BINARY, '-d', 'memory_limit=128M', '-r', $code, '--', dirname(__DIR__, 2) . '/vendor/autoload.php'];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $code = proc_close($p);
        $this->assertSame(0, $code, $out);
        $this->assertStringEndsWith('parsed', $out); // a startup notice may come first
    }

    public function test_a_very_long_boundary_costs_no_more_per_line(): void
    {
        $b = str_repeat('b', 250_000);
        $raw = "Content-Type: multipart/mixed; boundary=$b\n\n--$b\n\nx\n" . str_repeat("\n", 2_000_000) . "--$b--\n";
        // This process's own CPU time: waiting for a busy machine is not the parser's cost.
        $cpu = static function (): float {
            $used = getrusage();
            return $used['ru_utime.tv_sec'] + $used['ru_utime.tv_usec'] / 1e6;
        };
        $start = $cpu();
        $leaves = Mime::leaves(Mime::parse($raw));
        // About a second at most; building the delimiter anew on every line took about twenty.
        $this->assertLessThan(6.0, $cpu() - $start);
        $this->assertStringStartsWith('x', $leaves[0]['body']);
    }

    // ---- parse ----

    public function test_line_endings_of_every_kind_are_treated_alike(): void
    {
        foreach (["A: 1\r\n\r\nbody", "A: 1\n\nbody", "A: 1\r\rbody"] as $raw) {
            $m = Mime::parse($raw);
            $this->assertSame(['a' => ['1']], $m['headers']);
            $this->assertSame('body', $m['body']);
        }
    }

    public function test_a_message_that_starts_with_a_blank_line_has_no_headers(): void
    {
        $this->assertSame(['headers' => [], 'body' => "A: 1\nbody"], Mime::parse("\nA: 1\nbody"));
    }

    public function test_without_a_blank_line_everything_is_header_and_the_body_is_empty(): void
    {
        $m = Mime::parse("A: 1\nB: 2");
        $this->assertSame(['a' => ['1'], 'b' => ['2']], $m['headers']);
        $this->assertSame('', $m['body']);
        $this->assertSame(['headers' => [], 'body' => ''], Mime::parse(''));
    }

    public function test_only_the_first_blank_line_splits_headers_from_body(): void
    {
        $this->assertSame("one\n\ntwo", Mime::parse("A: 1\n\none\n\ntwo")['body']);
    }

    // ---- headers ----

    public function test_folded_headers_are_joined_with_a_single_space(): void
    {
        $h = Mime::headers("Subject: one\n two\n\tthree\nX: y");
        $this->assertSame(['one two three'], $h['subject']);
        $this->assertSame(['y'], $h['x']);
    }

    public function test_repeated_headers_keep_every_value_in_order_and_names_are_lowercased(): void
    {
        $h = Mime::headers("Received: a\nreceived: b\nRECEIVED: c");
        $this->assertSame(['a', 'b', 'c'], $h['received']);
        $this->assertSame('a', Mime::first($h, 'RECEIVED'));
        $this->assertNull(Mime::first($h, 'missing'));
    }

    public function test_lines_that_are_not_headers_are_skipped_and_values_are_trimmed(): void
    {
        $h = Mime::headers("garbage line\n: no name\nBad Name: x\nGood:   padded value  \nEmpty:");
        $this->assertSame(['good', 'empty'], array_keys($h));
        $this->assertSame(['padded value'], $h['good']);
        $this->assertSame([''], $h['empty']);
    }

    public function test_a_value_may_contain_colons(): void
    {
        $this->assertSame(['10:00:01 +0000'], Mime::headers('Date: 10:00:01 +0000')['date']);
    }

    // ---- contentType ----

    public function test_a_missing_or_empty_content_type_is_plain_text(): void
    {
        $this->assertSame(['type' => 'text/plain', 'params' => []], Mime::contentType(null));
        $this->assertSame(['type' => 'text/plain', 'params' => []], Mime::contentType(''));
        $this->assertSame(['type' => 'text/plain', 'params' => ['charset' => 'x']], Mime::contentType(' ; charset=x'));
    }

    public function test_parameters_are_read_quoted_or_bare_with_lowercase_keys(): void
    {
        $ct = Mime::contentType('Multipart/Report; Report-Type=delivery-status; BOUNDARY="a b"; x = y ');
        $this->assertSame('multipart/report', $ct['type']);
        $this->assertSame(['report-type' => 'delivery-status', 'boundary' => 'a b', 'x' => 'y'], $ct['params']);
    }

    public function test_escaped_quotes_in_a_quoted_value_are_unescaped_and_junk_parameters_are_ignored(): void
    {
        $ct = Mime::contentType('text/plain; name="a\"b"; =novalue; nothing; ok=1');
        $this->assertSame(['name' => 'a"b', 'ok' => '1'], $ct['params']);
    }

    // ---- leaves ----

    public function test_a_plain_message_is_one_leaf_with_its_body(): void
    {
        $l = Mime::leaves(Mime::parse("Subject: x\n\nhello"));
        $this->assertCount(1, $l);
        $this->assertSame(['text/plain', 'hello'], [$l[0]['type'], $l[0]['body']]);
    }

    public function test_a_multipart_without_a_boundary_is_a_single_undivided_leaf(): void
    {
        $l = Mime::leaves(Mime::parse("Content-Type: multipart/mixed\n\n--b\nx\n--b--"));
        $this->assertCount(1, $l);
        $this->assertSame('multipart/mixed', $l[0]['type']);
    }

    public function test_parts_are_returned_depth_first_in_order_and_preamble_and_epilogue_are_dropped(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=o\n\nignored preamble\n--o\nContent-Type: text/plain\n\none\n--o\n"
            . "Content-Type: multipart/alternative; boundary=i\n\n--i\nContent-Type: text/html\n\n<p>two</p>\n--i\nContent-Type: text/plain\n\nthree\n--i--\n"
            . "--o\nContent-Type: message/rfc822\n\nSubject: inner\n\nfour\n--o--\nignored epilogue";
        $l = Mime::leaves(Mime::parse($raw));
        $this->assertSame(['one', '<p>two</p>', 'three', "Subject: inner\n\nfour"], array_column($l, 'body'));
        $this->assertSame(['text/plain', 'text/html', 'text/plain', 'message/rfc822'], array_column($l, 'type'));
    }

    public function test_boundary_lines_may_have_trailing_whitespace_but_not_leading_text(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=b\n\n--b   \n\nA\n--b\n\nB\n x--b\nC\n--b--  \n";
        $this->assertSame(['A', "B\n x--b\nC"], array_column(Mime::leaves(Mime::parse($raw)), 'body'));
    }

    public function test_crlf_boundaries_work(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\n\r\nA\r\n--b--\r\n";
        $this->assertSame(['A'], array_column(Mime::leaves(Mime::parse($raw)), 'body'));
    }

    public function test_an_unterminated_multipart_still_yields_the_last_part(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=b\n\n--b\n\nA\n--b\n\nB";
        $this->assertSame(['A', 'B'], array_column(Mime::leaves(Mime::parse($raw)), 'body'));
    }

    public function test_a_multipart_with_no_boundary_lines_at_all_has_no_leaves(): void
    {
        $this->assertSame([], Mime::leaves(Mime::parse("Content-Type: multipart/mixed; boundary=b\n\njust text")));
    }

    public function test_nesting_is_followed_to_six_levels_and_the_seventh_is_left_as_text(): void
    {
        $five = Mime::leaves(Mime::parse($this->nest(5)));
        $this->assertSame(['inner'], array_column($five, 'body'));
        $six = Mime::leaves(Mime::parse($this->nest(6)));
        $this->assertSame(['inner'], array_column($six, 'body'));
        $seven = Mime::leaves(Mime::parse($this->nest(7)));
        $this->assertCount(1, $seven);
        $this->assertSame('multipart/mixed', $seven[0]['type'], 'the deepest multipart is not opened');
        $this->assertStringContainsString('inner', $seven[0]['body']);
    }

    public function test_a_starting_depth_counts_against_the_limit(): void
    {
        $l = Mime::leaves(Mime::parse($this->nest(1)), 6);
        $this->assertSame('multipart/mixed', $l[0]['type']);
    }

    public function test_the_part_budget_is_shared_across_levels_not_per_level(): void
    {
        $inner = '';
        for ($i = 0; $i < 60; $i++) $inner .= "--i\nContent-Type: text/plain\n\nx$i\n";
        $inner .= "--i--\n";
        $raw = "Content-Type: multipart/mixed; boundary=o\n\n";
        for ($k = 0; $k < 5; $k++) $raw .= "--o\nContent-Type: multipart/mixed; boundary=i\n\n$inner";
        $raw .= "--o--\n";
        $this->assertLessThanOrEqual(100, count(Mime::leaves(Mime::parse($raw))));
    }

    // ---- transfer encodings ----

    public function test_base64_bodies_are_decoded_with_line_breaks_ignored(): void
    {
        $raw = "Content-Type: text/plain\nContent-Transfer-Encoding: BASE64\n\n" . chunk_split(base64_encode('hello there'), 4, "\n");
        $this->assertSame('hello there', Mime::leaves(Mime::parse($raw))[0]['body']);
    }

    public function test_garbage_base64_becomes_whatever_decodes_and_never_an_error(): void
    {
        $raw = "Content-Transfer-Encoding: base64\n\n!!!!";
        $this->assertSame('', Mime::leaves(Mime::parse($raw))[0]['body']);
        $this->assertIsString(Mime::leaves(Mime::parse("Content-Transfer-Encoding: base64\n\naGVsbG8=\n@@@"))[0]['body']);
    }

    public function test_quoted_printable_bodies_are_decoded_including_soft_breaks(): void
    {
        $raw = "Content-Transfer-Encoding: quoted-printable\n\nit=27s a=\n long line =C3=A9";
        $this->assertSame("it's a long line \xC3\xA9", Mime::leaves(Mime::parse($raw))[0]['body']);
    }

    public function test_unknown_encodings_leave_the_body_alone(): void
    {
        foreach (['7bit', '8bit', 'binary', 'x-uuencode', ''] as $enc) {
            $this->assertSame('=41', Mime::leaves(Mime::parse("Content-Transfer-Encoding: $enc\n\n=41"))[0]['body'], $enc);
        }
    }

    public function test_each_part_is_decoded_by_its_own_header(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=b\n\n--b\nContent-Transfer-Encoding: base64\n\n" . base64_encode('A')
            . "\n--b\nContent-Transfer-Encoding: quoted-printable\n\n=42\n--b\n\nC\n--b--";
        $this->assertSame(['A', 'B', 'C'], array_column(Mime::leaves(Mime::parse($raw)), 'body'));
    }

    public function test_hostile_input_never_throws(): void
    {
        foreach (["\0\0\0", str_repeat('--', 1000), "Content-Type: multipart/x; boundary=\n\n----\n", "Content-Type: ;;;;\n\nx", "\xFF\xFE: \xFF\n\n\xFF"] as $raw) {
            $this->assertIsArray(Mime::leaves(Mime::parse($raw)));
        }
    }
}
