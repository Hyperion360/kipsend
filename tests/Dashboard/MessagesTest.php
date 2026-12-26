<?php // tests/Dashboard/MessagesTest.php
namespace App\Tests\Dashboard;

final class MessagesTest extends DashboardTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedMessage('pub-ann-1', 'ann@dest.test', 'delivered', '2026-11-01 10:00:00', 1, null, 'Welcome Ann');
        $this->seedMessage('pub-ann-2', 'ann.lee@dest.test', 'bounced', '2026-11-02 10:00:00', 1, null, 'Second note');
        $this->seedMessage('pub-bob-1', 'bob@dest.test', 'deferred', '2026-11-03 10:00:00', 2, null, 'Newsletter');
    }

    public function test_it_lists_newest_first_with_status_text(): void
    {
        $body = $this->ok($this->admin->get('/messages'));
        $this->assertLessThan(strpos($body, 'ann@dest.test'), strpos($body, 'bob@dest.test'));
        foreach (['Delivered', 'Bounced', 'Deferred', 'Welcome Ann', 'newsletter.test'] as $s) $this->assertStringContainsString($s, $body);
        $this->assertStringContainsString('/messages/show/pub-bob-1', $body);
    }

    public function test_the_accepted_status_can_be_filtered(): void
    {
        $this->seedMessage('pub-acc-1', 'carl@dest.test', 'accepted', '2026-11-04 10:00:00', 1, null, 'Relay note');
        $body = $this->ok($this->admin->get('/messages', ['status' => 'accepted']));
        $this->assertStringContainsString('carl@dest.test', $body);
        $this->assertStringNotContainsString('bob@dest.test', $body);
        $this->assertStringContainsString('<option value="accepted" selected>', $this->ok($this->admin->get('/messages', ['status' => 'accepted'])));
    }

    public function test_filters_narrow_the_list(): void
    {
        $get = fn (array $q) => $this->ok($this->admin->get('/messages', $q));
        $b = $get(['status' => 'bounced']);
        $this->assertStringContainsString('ann.lee@dest.test', $b);
        $this->assertStringNotContainsString('bob@dest.test', $b);

        $exact = $get(['recipient' => 'ann@dest.test']);
        $this->assertStringContainsString('Welcome Ann', $exact);
        $this->assertStringNotContainsString('ann.lee@dest.test', $exact);

        $prefix = $get(['recipient' => 'ann*']);
        $this->assertStringContainsString('ann@dest.test', $prefix);
        $this->assertStringContainsString('ann.lee@dest.test', $prefix);
        $this->assertStringNotContainsString('bob@dest.test', $prefix);

        $dom = $get(['domain' => 'newsletter.test']);
        $this->assertStringContainsString('bob@dest.test', $dom);
        $this->assertStringNotContainsString('ann@dest.test', $dom);

        $range = $get(['from' => '2026-11-02', 'until' => '2026-11-02']);
        $this->assertStringContainsString('ann.lee@dest.test', $range);
        $this->assertStringNotContainsString('bob@dest.test', $range);
        $this->assertStringNotContainsString('>ann@dest.test<', $range);

        $none = $get(['status' => 'failed']);
        $this->assertStringContainsString('No messages match these filters', $none);
        $this->assertStringContainsString('Clear Filters', $none);
    }

    public function test_junk_filter_values_are_ignored_and_escaped(): void
    {
        $body = $this->ok($this->admin->get('/messages', ['status' => 'nonsense', 'from' => 'not-a-date', 'recipient' => '"><script>alert(1)</script>']));
        $this->assertStringNotContainsString('<script>alert(1)', $body);
        $this->assertStringContainsString('&quot;&gt;&lt;script&gt;', $body);
    }

    public function test_it_pages_at_25(): void
    {
        for ($i = 0; $i < 30; $i++) $this->seedMessage(sprintf('bulk-%02d', $i), "bulk$i@dest.test", 'delivered', sprintf('2026-10-01 10:00:%02d', $i));
        $first = $this->ok($this->admin->get('/messages'));
        $this->assertSame(25, substr_count($first, '/messages/show/'));
        $this->assertStringContainsString('page=2', $first);
        $second = $this->ok($this->admin->get('/messages', ['page' => 2]));
        $this->assertSame(8, substr_count($second, '/messages/show/'), '33 messages, 25 on page one');
        $this->assertStringContainsString('page=1', $second);
        $this->assertStringContainsString('No more messages', $this->ok($this->admin->get('/messages', ['page' => 9])));
    }

    public function test_detail_shows_headers_and_the_event_timeline_in_order(): void
    {
        $this->db->query("INSERT INTO api_keys (name, key_prefix, key_hash, created_at) VALUES ('mailer','ks_zzzzzz','h','2026-01-01')");
        $this->db->query("UPDATE messages SET api_key_id = 1 WHERE public_id = 'pub-ann-2'");
        $id = (int) $this->db->one("SELECT id FROM messages WHERE public_id = 'pub-ann-2'")['id'];
        $this->seedEvent($id, 'bounced', '550 5.1.1 <ann.lee@dest.test>: User unknown', 'hard', '2026-11-02 10:00:09');
        $this->seedEvent($id, 'deferred', '451 4.7.1 Greylisted, try later', 'soft', '2026-11-02 10:00:03');
        $body = $this->ok($this->admin->get('/messages/show/pub-ann-2'));

        foreach (['Second note', 'hi@example.com', 'ann.lee@dest.test', '&lt;pub-ann-2@example.com&gt;', 'mailer', '550 5.1.1 &lt;ann.lee@dest.test&gt;: User unknown',
                  '5.1.1', 'mx.dest.test[1.2.3.4]:25', 'Hard failure', 'Soft failure'] as $needle) {
            $this->assertStringContainsString($needle, $body, $needle);
        }
        $this->assertLessThan(strpos($body, 'User unknown'), strpos($body, 'Greylisted'), 'oldest event first');
    }

    public function test_detail_of_a_message_without_events_and_of_a_missing_one(): void
    {
        $this->assertStringContainsString('No delivery events yet', $this->ok($this->admin->get('/messages/show/pub-bob-1')));
        $this->assertSame(404, $this->admin->get('/messages/show/nope')->status);
    }

    /** The matches are sorted on the index alone, so only the rows of the page itself are read. */
    public function test_a_prefix_search_reads_only_the_rows_it_shows(): void
    {
        $seen = [];
        $this->db->onQuery(function (string $sql) use (&$seen): void { $seen[] = $sql; });
        (new \App\Dashboard\MessageList($this->db))->page(['recipient' => 'ann*'], 1);

        $plan = implode("\n", array_column($this->db->all('EXPLAIN QUERY PLAN ' . $seen[0]), 'detail'));
        $this->assertStringContainsString('USING COVERING INDEX idx_messages_to', $plan);
        $this->assertStringNotContainsString('SCAN messages', $plan);
    }
}
