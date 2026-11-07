<?php // tests/Mail/SuppressionsEdgeCasesTest.php
namespace App\Tests\Mail;

use App\Mail\{SuppressMap, Suppressions};
use App\Ops\Settings;
use App\Tests\Ops\OpsTestCase;
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

/** Which suppression wins when two meet, how expiry is read, and the nudge that tells the Postfix map to refresh. */
final class SuppressionsEdgeCasesTest extends OpsTestCase
{
    private Suppressions $sup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sup = new Suppressions($this->db);
    }

    private function row(string $email): ?array { return $this->db->one('SELECT * FROM suppressions WHERE email = ?', [strtolower($email)]); }

    private function dirty(): ?string { return (new Settings($this->db))->get(SuppressMap::DIRTY_KEY); }

    private function clean(): void { (new Settings($this->db))->delete(SuppressMap::DIRTY_KEY); }

    private function past(): string { return gmdate('Y-m-d H:i:s', time() - 60); }
    private function future(): string { return gmdate('Y-m-d H:i:s', time() + 3600); }

    // ---- among ----

    public function test_among_with_nothing_asked_asks_the_database_nothing(): void
    {
        $queries = 0;
        $this->db->onQuery(function () use (&$queries) { $queries++; });
        $this->assertSame([], $this->sup->among([]));
        $this->assertSame(0, $queries);
    }

    public function test_among_folds_case_dedupes_and_answers_in_lowercase_with_one_query(): void
    {
        $this->sup->add('Ann@Dest.test', 'manual', 't');
        $queries = 0;
        $this->db->onQuery(function () use (&$queries) { $queries++; });
        $r = $this->sup->among(['ANN@dest.test', 'ann@dest.test', 'Bob@dest.test']);
        $this->assertSame(['ann@dest.test' => 'manual'], $r);
        $this->assertSame(1, $queries);
    }

    public function test_among_ignores_lapsed_rows_and_keeps_live_and_permanent_ones(): void
    {
        $this->sup->add('lapsed@dest.test', 'soft_bounce', 't', null, null, $this->past());
        $this->sup->add('live@dest.test', 'soft_bounce', 't', null, null, $this->future());
        $this->sup->add('forever@dest.test', 'hard_bounce', 't');
        $r = $this->sup->among(['lapsed@dest.test', 'live@dest.test', 'forever@dest.test']);
        ksort($r);
        $this->assertSame(['forever@dest.test' => 'hard_bounce', 'live@dest.test' => 'soft_bounce'], $r);
    }

    public function test_among_handles_a_few_hundred_addresses_in_one_statement(): void
    {
        $emails = array_map(fn($i) => "u$i@dest.test", range(1, 300));
        $this->sup->add('u150@dest.test', 'manual', 't');
        $this->assertSame(['u150@dest.test' => 'manual'], $this->sup->among($emails));
    }

    // ---- add / remove ----

    public function test_add_replaces_everything_about_an_existing_row_including_making_it_permanent_again(): void
    {
        $this->sup->add('a@dest.test', 'soft_bounce', 'first', '4.2.2', 'full', $this->future());
        $this->sup->add('A@dest.test', 'manual', 'second');
        $row = $this->row('a@dest.test');
        $this->assertSame(['manual', 'second', null, null, null], [$row['reason'], $row['source'], $row['dsn'], $row['detail'], $row['expires_at']]);
        $this->assertSame(1, (int) $this->db->one('SELECT COUNT(*) n FROM suppressions')['n']);
    }

    public function test_add_keeps_the_original_creation_time(): void
    {
        $this->sup->add('a@dest.test', 'manual', 't');
        $this->db->query("UPDATE suppressions SET created_at = '2020-01-01 00:00:00'");
        $this->sup->add('a@dest.test', 'complaint', 't');
        $this->assertSame('2020-01-01 00:00:00', $this->row('a@dest.test')['created_at']);
    }

    public function test_remove_is_case_insensitive_idempotent_and_marks_the_map_stale_each_time(): void
    {
        $this->sup->add('a@dest.test', 'manual', 't');
        $this->clean();
        $this->sup->remove('A@DEST.test');
        $this->assertNull($this->row('a@dest.test'));
        $this->assertSame('1', $this->dirty());
        $this->clean();
        $this->sup->remove('a@dest.test');
        $this->assertSame('1', $this->dirty(), 'removing a missing address still nudges, which is harmless');
    }

    // ---- addPermanent ----

    public function test_a_permanent_suppression_never_downgrades_another_permanent_one(): void
    {
        $this->sup->addPermanent('a@dest.test', 'complaint', 'fbl', null, 'spam report');
        $this->sup->addPermanent('a@dest.test', 'hard_bounce', 'dsn', '5.1.1', 'no such user');
        $row = $this->row('a@dest.test');
        $this->assertSame(['complaint', 'fbl', null, 'spam report'], [$row['reason'], $row['source'], $row['dsn'], $row['detail']]);
    }

    public function test_a_permanent_suppression_replaces_a_live_temporary_one_and_clears_its_expiry(): void
    {
        $this->sup->add('a@dest.test', 'soft_bounce', 'streak', '4.2.2', 'full', $this->future());
        $this->sup->addPermanent('a@dest.test', 'hard_bounce', 'dsn', '5.1.1', 'gone');
        $row = $this->row('a@dest.test');
        $this->assertSame(['hard_bounce', 'dsn', '5.1.1', 'gone', null], [$row['reason'], $row['source'], $row['dsn'], $row['detail'], $row['expires_at']]);
    }

    public function test_a_permanent_suppression_replaces_a_lapsed_one_and_restamps_it(): void
    {
        $this->sup->add('a@dest.test', 'soft_bounce', 'streak', null, null, $this->past());
        $this->db->query("UPDATE suppressions SET created_at = '2020-01-01 00:00:00'");
        $this->sup->addPermanent('a@dest.test', 'hard_bounce', 'dsn');
        $row = $this->row('a@dest.test');
        $this->assertSame(['hard_bounce', null], [$row['reason'], $row['expires_at']]);
        $this->assertNotSame('2020-01-01 00:00:00', $row['created_at']);
    }

    public function test_a_bulk_caller_can_hold_back_the_nudge_and_send_it_once(): void
    {
        $this->clean();
        $this->sup->addPermanent('a@dest.test', 'hard_bounce', 'dsn', null, null, false);
        $this->sup->addPermanent('b@dest.test', 'hard_bounce', 'dsn', null, null, false);
        $this->assertNull($this->dirty());
        $this->sup->markDirty();
        $this->assertSame('1', $this->dirty());
    }

    // ---- addTemporary ----

    public function test_a_temporary_suppression_expires_after_the_given_days(): void
    {
        $this->sup->addTemporary('a@dest.test', 'soft_bounce', 'streak', '4.2.2', 'full', 7);
        $exp = strtotime($this->row('a@dest.test')['expires_at'] . ' UTC');
        $this->assertEqualsWithDelta(time() + 7 * 86400, $exp, 5);
        $this->sup->addTemporary('b@dest.test', 'soft_bounce', 'streak');
        $this->assertEqualsWithDelta(time() + 30 * 86400, strtotime($this->row('b@dest.test')['expires_at'] . ' UTC'), 5, 'the default is 30 days');
    }

    public function test_a_temporary_suppression_never_replaces_a_live_or_permanent_one(): void
    {
        $this->sup->addPermanent('perm@dest.test', 'hard_bounce', 'dsn');
        $this->sup->add('live@dest.test', 'soft_bounce', 'old', null, null, $this->future());
        $this->sup->addTemporary('perm@dest.test', 'soft_bounce', 'streak');
        $this->sup->addTemporary('live@dest.test', 'soft_bounce', 'streak', null, null, 90);
        $this->assertSame(['hard_bounce', null], [$this->row('perm@dest.test')['reason'], $this->row('perm@dest.test')['expires_at']]);
        $this->assertSame('old', $this->row('live@dest.test')['source'], 'the live row keeps its own terms, expiry included');
        $this->assertLessThan(gmdate('Y-m-d H:i:s', time() + 86400), $this->row('live@dest.test')['expires_at'], 'the 90 day request did not extend it');
    }

    public function test_a_temporary_suppression_replaces_a_lapsed_row(): void
    {
        $this->sup->add('a@dest.test', 'soft_bounce', 'old', null, null, $this->past());
        $this->sup->addTemporary('a@dest.test', 'soft_bounce', 'new', null, null, 5);
        $this->assertSame('new', $this->row('a@dest.test')['source']);
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s'), $this->row('a@dest.test')['expires_at']);
    }

    // ---- removeIfReason ----

    public function test_remove_if_reason_only_removes_a_matching_row_and_only_nudges_when_it_did(): void
    {
        $this->sup->add('a@dest.test', 'soft_bounce', 't');
        $this->clean();
        $this->assertFalse($this->sup->removeIfReason('a@dest.test', 'hard_bounce'));
        $this->assertNotNull($this->row('a@dest.test'));
        $this->assertNull($this->dirty());
        $this->assertFalse($this->sup->removeIfReason('nobody@dest.test', 'soft_bounce'));
        $this->assertTrue($this->sup->removeIfReason('A@Dest.test', 'soft_bounce'));
        $this->assertNull($this->row('a@dest.test'));
        $this->assertSame('1', $this->dirty());
    }

    // ---- purgeExpired ----

    public function test_purge_removes_only_lapsed_rows_announces_each_and_nudges_once(): void
    {
        $this->sup->add('lapsed1@dest.test', 'soft_bounce', 't', null, null, $this->past());
        $this->sup->add('lapsed2@dest.test', 'soft_bounce', 't', null, null, $this->past());
        $this->sup->add('live@dest.test', 'soft_bounce', 't', null, null, $this->future());
        $this->sup->add('forever@dest.test', 'hard_bounce', 't');
        $this->clean();

        $this->assertSame(2, $this->sup->purgeExpired());
        $this->assertSame(['forever@dest.test', 'live@dest.test'], array_column($this->db->all('SELECT email FROM suppressions ORDER BY email'), 'email'));
        $events = $this->db->all("SELECT payload FROM webhook_events WHERE event = 'suppression.removed' ORDER BY id");
        $this->assertCount(2, $events);
        $data = json_decode($events[0]['payload'], true)['data'];
        $this->assertSame(['lapsed1@dest.test', 'soft_bounce', 'expired'], [$data['email'], $data['reason'], $data['source']]);
        $this->assertSame('1', $this->dirty());
    }

    public function test_purge_with_nothing_to_do_returns_zero_emits_nothing_and_does_not_nudge(): void
    {
        $this->sup->add('forever@dest.test', 'hard_bounce', 't');
        $this->clean();
        $this->assertSame(0, $this->sup->purgeExpired());
        $this->assertSame(0, (int) $this->db->one('SELECT COUNT(*) n FROM webhook_events')['n']);
        $this->assertNull($this->dirty());
    }

    public function test_purge_is_all_or_nothing_if_an_event_cannot_be_written(): void
    {
        $this->sup->add('lapsed@dest.test', 'soft_bounce', 't', null, null, $this->past());
        $this->db->query("CREATE TRIGGER no_events BEFORE INSERT ON webhook_events BEGIN SELECT RAISE(ABORT, 'disk full'); END");
        try {
            $this->sup->purgeExpired();
            $this->fail('The error must reach the caller.');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('disk full', $e->getMessage());
        }
        $this->assertNotNull($this->row('lapsed@dest.test'), 'the delete was undone with the failed event');
    }

    // ---- the nudge on an old database ----

    public function test_a_database_without_the_settings_table_still_accepts_suppressions(): void
    {
        $app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app']);
        $db = $app->container->make(Database::class);
        (require dirname(__DIR__, 2) . '/app/migrations/014_create_suppressions.php')->up($db);
        $sup = new Suppressions($db);
        $sup->add('a@dest.test', 'manual', 't');
        $sup->addPermanent('b@dest.test', 'hard_bounce', 't');
        $sup->addTemporary('c@dest.test', 'soft_bounce', 't');
        $sup->remove('a@dest.test');
        $this->assertTrue($sup->removeIfReason('c@dest.test', 'soft_bounce'));
        $this->assertSame(['b@dest.test' => 'hard_bounce'], $sup->among(['a@dest.test', 'b@dest.test', 'c@dest.test']));
    }
}
