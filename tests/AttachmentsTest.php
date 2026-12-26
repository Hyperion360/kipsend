<?php // tests/AttachmentsTest.php
namespace App\Tests;
use App\Mail\{ApiError, ApiKeys, Attachments, MessageBuilder, RecipientDomains, SendService, SendServiceFactory, Sendmail, Suppressions};
use App\Mail\Bounce\LogProcessor;
use App\Provider\Acs\{AcsPayload, AcsTransport};
use App\Provider\ProviderConfig;
use Kip\{App, Database};
use Kip\Testing\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttachmentsTest extends TestCase
{
    private const MB = 1024 * 1024;

    private ?string $spool = null;
    private Database $db;
    private TestClient $client;
    private string $key;
    private int $lookups = 0;

    protected function tearDown(): void
    {
        if ($this->spool === null) return;
        foreach (glob($this->spool . '/*') ?: [] as $f) unlink($f);
        rmdir($this->spool);
        putenv('KIPSEND_SPOOL');
    }

    // Parsing

    /** @return array{filename:string,content:string,content_type?:string} */
    private static function item(string $name = 'a.txt', string $bytes = 'hello', ?string $type = null): array
    {
        $item = ['filename' => $name, 'content' => base64_encode($bytes)];
        return $type === null ? $item : $item + ['content_type' => $type];
    }

    private function assertRefused(string $code, mixed $in): void
    {
        try {
            Attachments::parse($in);
            $this->fail("expected $code");
        } catch (ApiError $e) {
            $this->assertSame([422, $code], [$e->status, $e->errorCode]);
        }
    }

    public function testParseDecodesContentAndDefaultsTheType(): void
    {
        $this->assertSame(
            [['filename' => 'a.txt', 'content_type' => 'application/octet-stream', 'content' => "\x00\xffbytes"]],
            Attachments::parse([self::item('a.txt', "\x00\xffbytes")])
        );
        $this->assertSame('text/csv', Attachments::parse([self::item(type: 'text/csv')])[0]['content_type']);
        $this->assertSame('application/octet-stream', Attachments::parse([self::item() + ['content_type' => null]])[0]['content_type']);
        $this->assertSame([], Attachments::parse([]));
    }

    /** @return array<string,array{mixed}> */
    public static function badShapes(): array
    {
        return [
            'string' => ['file'], 'number' => [1], 'false' => [false], 'null' => [null],
            'object instead of list' => [['a' => self::item()]],
            'entry not an object' => [['file']],
            'entry is a list' => [[['a.txt', 'aGk=']]],
            'no filename' => [[['content' => 'aGk=']]],
            'no content' => [[['filename' => 'a.txt']]],
            'filename not a string' => [[['filename' => 1, 'content' => 'aGk=']]],
            'content not a string' => [[['filename' => 'a.txt', 'content' => ['aGk=']]]],
            'type not a string' => [[['filename' => 'a.txt', 'content' => 'aGk=', 'content_type' => 5]]],
        ];
    }

    #[DataProvider('badShapes')]
    public function testParseRefusesABadShape(mixed $in): void
    {
        $this->assertRefused('invalid_attachments', $in);
    }

    public function testTenAttachmentsPassAndElevenDoNot(): void
    {
        $this->assertCount(10, Attachments::parse(array_fill(0, 10, self::item())));
        $this->assertRefused('too_many_attachments', array_fill(0, 11, self::item()));
    }

    public function testFilenameLengthBoundary(): void
    {
        $this->assertSame(200, strlen(Attachments::parse([self::item(str_repeat('a', 200))])[0]['filename']));
        $this->assertRefused('invalid_attachment_filename', [self::item(str_repeat('a', 201))]);
        // The limit is bytes, not characters.
        $this->assertCount(1, Attachments::parse([self::item(str_repeat("\u{00e9}", 100))]));
        $this->assertRefused('invalid_attachment_filename', [self::item(str_repeat("\u{00e9}", 100) . 'a')]);
    }

    /** Joiners and direction marks are ordinary text in some scripts and in emoji; they cannot reorder an extension. */
    public function testFilenameKeepsJoinersAndDirectionMarks(): void
    {
        foreach (["\u{1F468}\u{200D}\u{1F469}.jpg", "\u{0645}\u{06CC}\u{200C}\u{0634}.pdf", "\u{05D3}\u{05D5}\u{05D7}\u{200F}.pdf"] as $name) {
            $this->assertSame($name, Attachments::parse([self::item($name)])[0]['filename']);
        }
    }

    /** @return array<string,array{string}> */
    public static function badNames(): array
    {
        return [
            'empty' => [''], 'crlf' => ["a\r\nBcc: x@evil.test"], 'cr' => ["a\rb"], 'lf' => ["a\nb"], 'trailing newline' => ["a.txt\n"],
            'nul' => ["a\0b"], 'tab' => ["a\tb"], 'del' => ["a\x7fb"], 'c1 control' => ["a\u{0085}b"], 'quote' => ['a"b'],
            'slash' => ['a/b'], 'backslash' => ['a\\b'], 'not utf-8' => ["a\xff.txt"], 'cut utf-8' => ["a\xc3"],
            'line separator' => ["a\u{2028}b"], 'paragraph separator' => ["a\u{2029}b"],
            'right-to-left override' => ["invoice\u{202E}fdp.exe"], 'embedding' => ["a\u{202A}b"], 'isolate' => ["a\u{2067}b"],
        ];
    }

    #[DataProvider('badNames')]
    public function testParseRefusesABadFilename(string $name): void
    {
        $this->assertRefused('invalid_attachment_filename', [['filename' => $name, 'content' => 'aGk=']]);
    }

    public function testContentTypeBoundaryAndShape(): void
    {
        $at = 'a/' . str_repeat('b', 125);
        $this->assertSame($at, Attachments::parse([self::item(type: $at)])[0]['content_type']);
        $this->assertRefused('invalid_attachment_type', [self::item(type: $at . 'b')]);
        foreach (['', 'text', 'text/', '/plain', "text/plain\n", "text/plain\r\nBcc: x@y.test", 'text/plain; charset=utf-8', 'Text/Plain', 'a/b/c'] as $bad) {
            $this->assertRefused('invalid_attachment_type', [self::item(type: $bad)]);
        }
    }

    /** RFC 2046 does not allow these to be base64 encoded, and a multipart type would also need a boundary. */
    public function testMessageAndMultipartTypesAreRefused(): void
    {
        foreach (['message/rfc822', 'message/partial', 'multipart/mixed', 'multipart/form-data'] as $bad) {
            $this->assertRefused('invalid_attachment_type', [self::item(type: $bad)]);
        }
        // Only the top-level type counts.
        foreach (['application/vnd.ms-outlook-message', 'text/multipart', 'messages/x'] as $good) {
            $this->assertSame($good, Attachments::parse([self::item(type: $good)])[0]['content_type']);
        }
    }

    public function testContentThatIsNotBase64IsRefused(): void
    {
        foreach (['not base64!', 'aGk=aGk=', '====x', "aG\0k="] as $bad) {
            $this->assertRefused('invalid_attachment_content', [['filename' => 'a', 'content' => $bad]]);
        }
    }

    public function testDecodedTotalBoundary(): void
    {
        $max = 5 * self::MB;
        $this->assertSame($max, strlen(Attachments::parse([self::item(bytes: str_repeat('x', $max))])[0]['content']));
        $this->assertRefused('attachments_too_large', [self::item(bytes: str_repeat('x', $max + 1))]);
        // The limit is on the total, not on each file.
        $half = str_repeat('x', intdiv($max, 2));
        $this->assertCount(2, Attachments::parse([self::item(bytes: $half), self::item(bytes: $half)]));
        $this->assertRefused('attachments_too_large', [self::item(bytes: $half), self::item(bytes: $half . 'x')]);
    }

    public function testLineWrappedContentAtTheLimitIsAccepted(): void
    {
        $bytes = str_repeat('x', 5 * self::MB);
        $out = Attachments::parse([['filename' => 'a', 'content' => chunk_split(base64_encode($bytes))]]);
        $this->assertSame(strlen($bytes), strlen($out[0]['content']));
    }

    public function testAHugeStringIsRefusedOnItsLengthBeforeItIsDecoded(): void
    {
        // Not base64 at all: only the length check can give the size code.
        $this->assertRefused('attachments_too_large', [['filename' => 'a', 'content' => str_repeat('!', 8 * self::MB)]]);
    }

    // Message building

    /** @return array<string,mixed> */
    private static function input(?string $text, ?string $html, array $over = []): array
    {
        return $over + ['from_email' => 'hi@example.com', 'from_name' => 'Sender', 'to' => 'a@dest.test', 'subject' => 'Hello',
            'text' => $text, 'html' => $html, 'reply_to' => null, 'headers' => [], 'message_id' => 'msg_1@example.com',
            'date' => 1767225600, 'feedback_id' => '1:example.com:transactional:kipsend'];
    }

    private static function normalise(string $raw): string
    {
        return (string) preg_replace('/=_ks_[0-9a-f]{24}/', '=_ks_B', $raw);
    }

    /** Captured from the builder as it was before attachments existed, but for the line break in the two-part case. */
    public function testOutputWithoutAttachmentsIsUnchanged(): void
    {
        $head = "Date: Thu, 01 Jan 2026 00:00:00 +0000\r\nFrom: \"Sender\" <hi@example.com>\r\nTo: a@dest.test\r\nSubject: Hello\r\n"
            . "Message-ID: <msg_1@example.com>\r\nMIME-Version: 1.0\r\nFeedback-ID: 1:example.com:transactional:kipsend\r\n";
        $golden = [
            [self::input("Line one = caf\u{00e9}", null),
                $head . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nLine one =3D caf=C3=A9"],
            [self::input(null, '<p>Hi</p>'),
                $head . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n<p>Hi</p>"],
            [self::input("Hi\nthere", '<p>Hi</p>'),
                $head . "Content-Type: multipart/alternative; boundary=\"=_ks_B\"\r\n\r\n"
                . "--=_ks_B\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nHi\r\nthere\r\n"
                . "--=_ks_B\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n<p>Hi</p>\r\n"
                . "--=_ks_B--\r\n"],
        ];
        foreach ($golden as [$input, $expected]) {
            $this->assertSame($expected, self::normalise(MessageBuilder::build($input)));
            $this->assertSame($expected, self::normalise(MessageBuilder::build($input + ['attachments' => []])));
        }
    }

    public function testBodiesKeepTheirLineBreaksAsCrlfAndWrapWithinSeventySixColumns(): void
    {
        $words = str_repeat('word ', 30);
        $raw = MessageBuilder::build(self::input($words . "end \nsecond\r\nthird\rfourth", null));
        $body = explode("\r\n\r\n", $raw, 2)[1];
        foreach (["\r\r", '=0A', '=0D'] as $never) {
            $this->assertStringNotContainsString($never, $body);
        }
        $this->assertSame($words . "end \r\nsecond\r\nthird\r\nfourth", quoted_printable_decode($body));
        foreach (explode("\r\n", $body) as $line) {
            $this->assertLessThanOrEqual(76, strlen($line));
        }
    }

    /**
     * Splits a multipart entity on its own boundary.
     * @return array{0:string,1:list<string>} the header block and the parts
     */
    private static function split(string $entity): array
    {
        [$head, $body] = explode("\r\n\r\n", $entity, 2);
        self::assertSame(1, preg_match('/boundary="([^"]+)"/', $head, $m), 'no boundary');
        $chunks = explode('--' . $m[1], "\r\n" . $body);
        self::assertStringStartsWith('--', (string) array_pop($chunks), 'no closing delimiter');
        array_shift($chunks);
        // The CRLF after a delimiter ends its line; the one before the next belongs to that delimiter.
        return [$head, array_map(fn(string $c): string => substr($c, 2, -2), $chunks)];
    }

    /** @return array{0:string,1:string} headers and decoded body of a base64 part */
    private static function decoded(string $part): array
    {
        [$head, $body] = explode("\r\n\r\n", $part, 2);
        self::assertStringContainsString('Content-Transfer-Encoding: base64', $head);
        foreach (explode("\r\n", $body) as $line) self::assertLessThanOrEqual(76, strlen($line));
        return [$head, (string) base64_decode($body, true)];
    }

    public function testAttachmentsWrapASinglePartBody(): void
    {
        $bytes = random_bytes(1000);
        foreach ([['text/plain', 'Hi', null], ['text/html', null, 'Hi']] as [$type, $text, $html]) {
            $raw = MessageBuilder::build(self::input($text, $html, ['attachments' => [
                ['filename' => 'data.bin', 'content_type' => 'application/octet-stream', 'content' => $bytes],
                ['filename' => 'empty; file.csv', 'content_type' => 'text/csv', 'content' => ''],
            ]]));
            [$head, $parts] = self::split($raw);
            $this->assertStringContainsString('Content-Type: multipart/mixed;', $head);
            $this->assertStringNotContainsString('Content-Transfer-Encoding', $head);
            $this->assertCount(3, $parts);
            $this->assertSame("Content-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nHi", $parts[0]);
            [$h1, $b1] = self::decoded($parts[1]);
            $this->assertStringContainsString('Content-Type: application/octet-stream', $h1);
            $this->assertStringContainsString('Content-Disposition: attachment; filename="data.bin"', $h1);
            $this->assertSame($bytes, $b1);
            [$h2, $b2] = self::decoded($parts[2]);
            $this->assertStringContainsString('filename="empty; file.csv"', $h2);
            $this->assertSame('', $b2);
        }
    }

    public function testAttachmentsWrapTheAlternativeBody(): void
    {
        $raw = MessageBuilder::build(self::input('Plain', '<p>Rich</p>', ['attachments' => [
            ['filename' => 'a.pdf', 'content_type' => 'application/pdf', 'content' => 'PDF'],
        ]]));
        [$head, $parts] = self::split($raw);
        $this->assertStringContainsString('Content-Type: multipart/mixed;', $head);
        $this->assertCount(2, $parts);
        [$inner, $alternatives] = self::split($parts[0]);
        $this->assertStringContainsString('multipart/alternative', $inner);
        $this->assertCount(2, $alternatives);
        $this->assertStringEndsWith("\r\n\r\nPlain", $alternatives[0]);
        $this->assertStringEndsWith("\r\n\r\n<p>Rich</p>", $alternatives[1]);
        $this->assertSame('PDF', self::decoded($parts[1])[1]);
    }

    public function testANonAsciiFilenameUsesTheExtendedParameterAndShortLines(): void
    {
        $name = str_repeat("\u{00e9}", 100); // 200 bytes, about 600 once percent-encoded
        $raw = MessageBuilder::build(self::input('Hi', null, ['attachments' => [
            ['filename' => $name, 'content_type' => 'text/plain', 'content' => 'x'],
        ]]));
        foreach (explode("\r\n", $raw) as $line) $this->assertLessThanOrEqual(998, strlen($line));
        $unfolded = preg_replace('/\r\n(?=[ \t])/', '', self::split($raw)[1][1]);
        $this->assertStringContainsString(
            'Content-Disposition: attachment; filename="' . str_repeat('_', 100) . "\"; filename*=UTF-8''" . str_repeat('%C3%A9', 100) . "\r\n",
            $unfolded
        );
    }

    public function testTheBuilderRefusesALineBreakInAFilenameOrType(): void
    {
        foreach ([['filename' => "a\r\nX: y", 'content_type' => 'text/plain'], ['filename' => 'a', 'content_type' => "text/plain\r\nX: y"]] as $bad) {
            try {
                MessageBuilder::build(self::input('Hi', null, ['attachments' => [$bad + ['content' => 'x']]]));
                $this->fail('expected invalid_header');
            } catch (ApiError $e) {
                $this->assertSame('invalid_header', $e->errorCode);
            }
        }
    }

    /** SendService builds once to record the message and again to send it, so the two must match. */
    public function testTheSameInputBuildsTheSameBytes(): void
    {
        $input = self::input('Plain', '<p>Rich</p>', ['attachments' => [['filename' => 'a.txt', 'content_type' => 'text/plain', 'content' => 'x']]]);
        $raw = MessageBuilder::build($input);
        $this->assertSame($raw, MessageBuilder::build($input));
        // Two boundaries, the outer and the inner, and neither repeats for another message.
        preg_match_all('/boundary="([^"]+)"/', $raw, $m);
        $this->assertCount(2, array_unique($m[1]));
        preg_match_all('/boundary="([^"]+)"/', MessageBuilder::build(['message_id' => 'msg_2@example.com'] + $input), $other);
        $this->assertSame([], array_intersect($m[1], $other[1]));
    }

    // Azure body

    public function testAcsPayloadCarriesEachAttachment(): void
    {
        $body = AcsPayload::fromInput(self::input('Hi', null, ['attachments' => [
            ['filename' => 'a.pdf', 'content_type' => 'application/pdf', 'content' => "\x00PDF"],
            ['filename' => "caf\u{00e9}.csv", 'content_type' => 'text/csv', 'content' => 'a,b'],
        ]]));
        $this->assertSame([
            ['name' => 'a.pdf', 'contentType' => 'application/pdf', 'contentInBase64' => base64_encode("\x00PDF")],
            ['name' => "caf\u{00e9}.csv", 'contentType' => 'text/csv', 'contentInBase64' => base64_encode('a,b')],
        ], $body['attachments']);
    }

    public function testAcsSendPostsTheLargestAttachmentAndIsAccepted(): void
    {
        $this->boot([]);
        $sent = [];
        $suppressions = new Suppressions($this->db);
        $service = new SendService(
            db: $this->db,
            suppressions: $suppressions,
            sendmail: new Sendmail('/usr/bin/true'), // never reached in acs mode
            recipientDomains: new RecipientDomains($this->db, fn(string $d, string $t): array => $t === 'MX' ? ['mx.' . $d] : []),
            provider: new ProviderConfig('acs', null, null, 'kipsend', 'https://kip.communication.azure.com', 'a2V5', 'topsecret'),
            relayTransport: new AcsTransport('https://kip.communication.azure.com', 'a2V5', function (string $method, string $url, array $headers, string $body) use (&$sent): array {
                $sent[] = json_decode($body, true);
                return ['status' => 202, 'headers' => [], 'body' => ''];
            }),
            processor: new LogProcessor($this->db, $suppressions, null, true),
            attachments: true,
        );
        $bytes = random_bytes(5 * self::MB);
        $out = $service->send($this->db->one('SELECT * FROM api_keys'), [
            'from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 's', 'text' => 't',
            'attachments' => [self::item("caf\u{00e9}.bin", $bytes)],
        ]);
        // A transport refusal (the 10 MB request limit, say) would show as a failed row, not an exception.
        $this->assertSame('accepted', $out['messages'][0]['status']);
        $this->assertCount(1, $sent);
        $this->assertSame([['name' => "caf\u{00e9}.bin", 'contentType' => 'application/octet-stream', 'contentInBase64' => base64_encode($bytes)]], $sent[0]['attachments']);
    }

    public function testAcsPayloadAddsNothingWithoutAttachments(): void
    {
        $this->assertArrayNotHasKey('attachments', AcsPayload::fromInput(self::input('Hi', null)));
        $this->assertArrayNotHasKey('attachments', AcsPayload::fromInput(self::input('Hi', null, ['attachments' => []])));
    }

    // Config

    public function testOnlyTheFourOnWordsTurnAttachmentsOn(): void
    {
        $before = getenv('KIPSEND_ATTACHMENTS');
        try {
            $read = fn(): mixed => (require dirname(__DIR__) . '/config.php')['kipsend']['attachments'];
            putenv('KIPSEND_ATTACHMENTS');
            $this->assertFalse($read());
            foreach (['1', 'true', 'yes', 'on', 'TRUE', 'Yes', 'On'] as $v) {
                putenv("KIPSEND_ATTACHMENTS=$v");
                $this->assertTrue($read(), $v);
            }
            foreach (['', '0', 'false', 'no', 'off', '2', 'enabled'] as $v) {
                putenv("KIPSEND_ATTACHMENTS=$v");
                $this->assertFalse($read(), $v);
            }
        } finally {
            putenv($before === false ? 'KIPSEND_ATTACHMENTS' : "KIPSEND_ATTACHMENTS=$before");
        }
    }

    // Send API

    /** @param array<string,mixed> $config the 'kipsend' config handed to the factory */
    private function boot(array $config): void
    {
        $this->spool = sys_get_temp_dir() . '/kipsend-spool-' . bin2hex(random_bytes(4));
        mkdir($this->spool);
        putenv('KIPSEND_SPOOL=' . $this->spool);
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__) . '/app/views']);
        $c = $app->container;
        $this->db = $c->make(Database::class);
        foreach (glob(dirname(__DIR__) . '/app/migrations/*.php') as $f) {
            (require $f)->up($this->db);
        }
        $c->instance(Sendmail::class, new Sendmail(dirname(__DIR__) . '/bin/fake-sendmail'));
        $c->instance(RecipientDomains::class, new RecipientDomains($this->db, function (string $domain, string $type): array {
            $this->lookups++;
            return $type === 'MX' ? ['mx.' . $domain] : [];
        }));
        $c->instance(SendService::class, SendServiceFactory::make($c, $config));
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->key = (new ApiKeys($this->db))->create('test', null, 100);
        $this->client = new TestClient($app);
    }

    private function send(array $over): \Kip\Http\Response
    {
        return $this->client->postJson('/v1/send', $over + ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 's', 'text' => 't'],
            ['authorization' => 'Bearer ' . $this->key]);
    }

    private function assertNothingHappened(string $code, \Kip\Http\Response $res): void
    {
        $this->assertSame(422, $res->status, $res->body);
        $this->assertSame($code, json_decode($res->body, true)['error']['code']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM messages')['n']);
        $this->assertSame([], glob($this->spool . '/*.eml'));
        $this->assertSame(0, $this->lookups);
    }

    public function testWithTheFlagOffAttachmentsAreRefusedAndNoRowIsWritten(): void
    {
        $this->boot([]);
        foreach ([[self::item()], 'x', false, ['a' => 1]] as $given) {
            $this->assertNothingHappened('attachments_disabled', $this->send(['attachments' => $given]));
        }
    }

    public function testWithTheFlagOffAnEmptyOrNullFieldStillSends(): void
    {
        $this->boot([]);
        $this->assertSame(202, $this->send(['attachments' => []])->status);
        $this->assertSame(202, $this->send(['attachments' => null])->status);
    }

    public function testABadAttachmentIsRefusedBeforeAnyLookupOrWrite(): void
    {
        $this->boot(['attachments' => true]);
        $this->assertNothingHappened('invalid_attachment_filename', $this->send(['attachments' => [self::item(), self::item("a\r\nb")]]));
        $this->assertNothingHappened('invalid_attachment_type', $this->send(['attachments' => [self::item(type: "text/plain\n")]]));
        $this->assertNothingHappened('invalid_attachments', $this->send(['attachments' => 'x']));
    }

    public function testTotalTimesRecipientsBoundary(): void
    {
        $this->boot(['attachments' => true]);
        $each = intdiv(10 * self::MB, 3);
        $to = ['a@dest.test', 'b@dest.test', 'c@dest.test'];
        $this->assertNothingHappened('attachments_too_large', $this->send(['to' => $to, 'attachments' => [self::item(bytes: str_repeat('x', $each + 1))]]));
        $res = $this->send(['to' => $to, 'attachments' => [self::item(bytes: str_repeat('x', $each))]]);
        $this->assertSame(202, $res->status, $res->body);
    }

    /** A larger request limit for attachments must not let text and html grow with it. */
    public function testTextAndHtmlTogetherBoundary(): void
    {
        $this->boot(['attachments' => true]);
        $text = str_repeat('t', self::MB);
        foreach ([['text' => $text, 'html' => str_repeat('h', self::MB + 1)], ['text' => str_repeat('t', 2 * self::MB + 1)],
            ['text' => null, 'html' => str_repeat('h', 2 * self::MB + 1)]] as $over) {
            $this->assertNothingHappened('body_too_large', $this->send($over));
        }
        $res = $this->send(['text' => $text, 'html' => str_repeat('h', self::MB)]);
        $this->assertSame(202, $res->status, $res->body);
    }

    public function testTheStoredMessageAndSizeAreTheBytesHandedOver(): void
    {
        $this->boot(['attachments' => true]);
        // One message small enough to be kept for a retry, and one that only its size is kept for.
        foreach (['small' => 10, 'large' => SendService::RAW_KEEP_BYTES] as $case => $length) {
            $res = $this->send(['to' => ["$case-a@dest.test", "$case-b@dest.test"], 'html' => '<p>h</p>', 'unsubscribe' => false,
                'attachments' => [self::item(bytes: str_repeat('x', $length))]]);
            $this->assertSame(202, $res->status, $res->body);
        }
        $files = glob($this->spool . '/*.eml') ?: [];
        $this->assertCount(4, $files);
        foreach ($files as $file) {
            [$envelope, $delivered] = explode("\n", (string) file_get_contents($file), 2);
            $this->assertSame(1, preg_match('/bounce\+(msg_[0-9a-f]+)@/', $envelope, $m));
            $row = $this->db->one('SELECT to_email, size, raw_message FROM messages WHERE public_id = ?', [$m[1]]);
            $this->assertStringEndsWith(' ' . $row['to_email'], $envelope);
            $this->assertSame(strlen($delivered), (int) $row['size']);
            $this->assertSame(str_starts_with($row['to_email'], 'small') ? $delivered : null, $row['raw_message']);
        }
    }

    public function testEachRecipientGetsTheFileByteForByte(): void
    {
        $this->boot(['attachments' => true]);
        $bytes = random_bytes(5 * self::MB); // the largest allowed, to two people: exactly the 10 MB total
        $res = $this->send(['to' => ['a@dest.test', 'b@dest.test'], 'attachments' => [self::item("r\u{00e9}sum\u{00e9}.bin", $bytes)]]);
        $this->assertSame(202, $res->status, $res->body);
        $files = glob($this->spool . '/*.eml') ?: [];
        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $message = explode("\n", (string) file_get_contents($file), 2)[1]; // drop the fake's envelope line
            [, $parts] = self::split($message);
            $this->assertSame($bytes, self::decoded($parts[1])[1]);
        }
    }
}
