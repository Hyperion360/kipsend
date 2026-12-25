<?php // tests/Mail/SendServiceAcsTest.php
namespace App\Tests\Mail;

use App\Mail\{ApiKeys, RecipientDomains, SendService, Sendmail, Suppressions};
use App\Mail\Bounce\LogProcessor;
use App\Ops\Settings;
use App\Provider\ProviderConfig;
use App\Tests\Ops\OpsTestCase;
use Kip\Database;

/** The acs send path: the operation id is linked before the REST call, acceptance lands in row and response, and postfix/ses behavior is untouched. */
final class SendServiceAcsTest extends OpsTestCase
{
    /** A Transport double that records what it was handed and can observe the database mid-call. */
    private function fake(?string $returnId = null, ?\Throwable $throw = null): FakeTransport
    {
        return new FakeTransport($this->db, $returnId, $throw);
    }

    private function service(ProviderConfig $provider, \App\Mail\Transport $relay): SendService
    {
        return new SendService(
            db: $this->db,
            suppressions: new Suppressions($this->db),
            sendmail: new Sendmail('/usr/bin/true'), // never reached in acs mode
            recipientDomains: new RecipientDomains($this->db, fn(string $d, string $t): ?array => $t === 'MX' ? ['mx.' . $d] : []),
            provider: $provider,
            relayTransport: $relay,
            processor: new LogProcessor($this->db, new Suppressions($this->db), null, true),
        );
    }

    private function acs(): ProviderConfig
    {
        return new ProviderConfig('acs', null, null, 'kipsend', 'https://kip.communication.azure.com', 'a2V5', 'topsecret');
    }

    private function keyRow(): array
    {
        (new ApiKeys($this->db))->create('test-' . bin2hex(random_bytes(4)), null, 10);
        return $this->db->one('SELECT * FROM api_keys ORDER BY id DESC LIMIT 1');
    }

    /** One queued message through the acs path; returns [response row, transport fake]. */
    private function sendOne(ProviderConfig $provider, \App\Mail\Transport $relay, array $in = []): array
    {
        $out = $this->service($provider, $relay)->send($this->keyRow(), $in + [
            'from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'Hello', 'text' => 'T',
        ]);
        return [$out['messages'][0], $relay];
    }

    protected function setUp(): void
    {
        parent::setUp();
        (new Settings($this->db))->set('warmup_cap', 'off');
    }

    public function testAcsSendLinksTheOperationIdBeforeTheCall(): void
    {
        $relay = $this->fake();
        [$row, $relay] = $this->sendOne($this->acs(), $relay);
        // The fake read queue_links during deliver(): the link already existed mid-call.
        $this->assertSame(1, $relay->linksAtCall);
        $qid = $relay->seenMeta['operation_id'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $qid);
        $this->assertSame($this->db->one('SELECT id FROM messages WHERE public_id = ?', [$row['id']])['id'],
            $this->db->one('SELECT message_id FROM queue_links WHERE queue_id = ?', [$qid])['message_id']);
        $this->assertSame('accepted', $this->db->one('SELECT status FROM messages WHERE public_id = ?', [$row['id']])['status']);
    }

    public function testAcsUnsubscribeSendsTheLinkWithoutAMailtoAddress(): void
    {
        $relay = $this->fake();
        $service = new SendService(
            db: $this->db,
            suppressions: new Suppressions($this->db),
            sendmail: new Sendmail('/usr/bin/true'),
            recipientDomains: new RecipientDomains($this->db, fn(string $d, string $t): ?array => $t === 'MX' ? ['mx.' . $d] : []),
            unsubscribeTokens: new \App\Mail\UnsubscribeTokens('secret', 'https://send.example.com'),
            provider: $this->acs(),
            relayTransport: $relay,
            processor: new LogProcessor($this->db, new Suppressions($this->db), null, true),
        );
        $service->send($this->keyRow(), ['from' => 'hi@example.com', 'to' => 'a@dest.test', 'subject' => 'Hello', 'text' => 'T', 'unsubscribe' => true]);
        $headers = \App\Provider\Acs\AcsPayload::fromInput($relay->seenMeta['input'])['headers'];
        $this->assertStringStartsWith('<https://send.example.com/u/', $headers['List-Unsubscribe']);
        $this->assertStringNotContainsString('mailto:', $headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
    }

    public function testAcsSendAnswersAcceptedAndBumpsSentStats(): void
    {
        [$row, ] = $this->sendOne($this->acs(), $this->fake());
        $this->assertSame('accepted', $row['status']);
        $stats = $this->db->one('SELECT sent FROM daily_stats WHERE day = ? AND domain_id = 1', [substr(gmdate('Y-m-d H:i:s'), 0, 10)]);
        $this->assertSame(1, (int) $stats['sent']);
    }

    public function testAcsSendAlsoLinksADifferentIdTheProviderReturns(): void
    {
        [$row, $relay] = $this->sendOne($this->acs(), $this->fake('other-id'));
        $links = $this->db->all('SELECT queue_id FROM queue_links ORDER BY queue_id');
        $this->assertCount(2, $links);
        $qids = array_column($links, 'queue_id');
        $this->assertContains('other-id', $qids);
        $this->assertContains($relay->seenMeta['operation_id'], $qids);
        $this->assertSame('accepted', $row['status']);
    }

    public function testAcsFailureMarksTheMessageFailedAndLeavesNoAcceptedStatus(): void
    {
        [$row, ] = $this->sendOne($this->acs(), $this->fake(null, new \RuntimeException('boom')));
        $this->assertSame('failed', $row['status']);
        $dbRow = $this->db->one('SELECT status, detail FROM messages WHERE public_id = ?', [$row['id']]);
        $this->assertSame('failed', $dbRow['status']);
        $this->assertSame('boom', $dbRow['detail']);
        $this->assertSame(0, (int) $this->db->one("SELECT COUNT(*) AS n FROM messages WHERE status = 'accepted'")['n']);
    }

    public function testAnOutcomeThatLandsDuringTheSendIsNotStompedToAccepted(): void
    {
        $db = $this->db;
        $processor = new LogProcessor($db, new Suppressions($db), null, true);
        // Event Grid can report a delivery while the batch is still sending later
        // recipients: the report is linked, so it lands at once. The batch-end
        // acceptance write must not overwrite it.
        $relay = new class($db, $processor) implements \App\Mail\Transport {
            public function __construct(private Database $db, private LogProcessor $processor) {}
            public function deliver(string $envelopeFrom, array $recipients, string $raw, array $meta = []): ?string
            {
                $this->processor->process([['type' => 'outcome', 'kind' => 'sent', 'qid' => $meta['operation_id'],
                    'to' => 'a@dest.test', 'reply' => '250 ok', 'relay' => 'acs', 'provider' => true,
                    'ts' => gmdate('Y-m-d H:i:s')]]);
                return null;
            }
        };
        [$row, ] = $this->sendOne($this->acs(), $relay);
        $this->assertSame('delivered', $row['status'], 'a delivered outcome that landed mid-send must win');
        $this->assertSame('delivered', $this->db->one('SELECT status FROM messages WHERE public_id = ?', [$row['id']])['status']);
    }

    public function testAcsHeadersCarryOnlyOurId(): void
    {
        [$row, $relay] = $this->sendOne($this->acs(), $this->fake());
        $this->assertSame(['X-Kipsend-Id' => $row['id']], $relay->seenMeta['input']['extra']);
    }

    public function testPostfixAndSesAreUnchanged(): void
    {
        // Postfix: no meta reaches the transport, and nothing is linked.
        [$row, $relay] = $this->sendOne(new ProviderConfig(), $this->fake());
        $this->assertSame([], $relay->seenMeta);
        $this->assertSame('queued', $row['status']);
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) AS n FROM queue_links')['n']);

        // SES: the extra headers stay the configuration-set pair, written into the raw message.
        $ses = new ProviderConfig('ses', null, null, 'kipsend');
        [$row, $relay] = $this->sendOne($ses, $this->fake());
        $this->assertStringContainsString("X-SES-CONFIGURATION-SET: kipsend", $relay->seenRaw);
        $this->assertStringContainsString("X-Kipsend-Id: {$row['id']}", $relay->seenRaw);
        $this->assertSame([], $relay->seenMeta, 'ses hands off with no meta, as before');
        $this->assertSame('queued', $row['status']);
    }
}

/** Records one deliver() call and the queue_links state it saw. */
final class FakeTransport implements \App\Mail\Transport
{
    public array $seenMeta = [];
    public string $seenRaw = '';
    public int $linksAtCall = 0;

    public function __construct(private Database $db, private ?string $returnId = null, private ?\Throwable $throw = null) {}

    public function deliver(string $envelopeFrom, array $recipients, string $raw, array $meta = []): ?string
    {
        $this->seenMeta = $meta;
        $this->seenRaw = $raw;
        $qid = $meta['operation_id'] ?? null;
        if (is_string($qid) && $qid !== '') {
            $this->linksAtCall = (int) ($this->db->one('SELECT COUNT(*) AS n FROM queue_links WHERE queue_id = ?', [$qid])['n'] ?? 0);
        }
        if ($this->throw !== null) throw $this->throw;
        return $this->returnId;
    }
}
