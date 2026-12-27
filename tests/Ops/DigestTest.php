<?php // tests/Ops/DigestTest.php
namespace App\Tests\Ops;
use App\Ops\{Alerts, Digest, WarmUp};

final class DigestTest extends OpsTestCase
{
    public function test_it_reports_the_day_in_plain_words(): void
    {
        $this->traffic(100, 4, 1);
        $this->db->query("INSERT INTO suppressions (email, reason, source, created_at) VALUES ('x@dest.test','hard_bounce','dsn',?)", [$this->stamp(-3600)]);
        $this->alerts->report('breaker:domain:example.com', Alerts::WARN, 'Close to a pause', 'Bounce rate is high.');
        $this->db->query("UPDATE api_keys SET paused_at = 'x' WHERE 0");
        $d = (new Digest($this->db, $this->alerts, new WarmUp($this->db, 50, 20000, fn() => $this->now), false, fn() => $this->now))->build();
        $this->assertStringContainsString('Daily summary', $d['subject']);
        $body = $d['body'];
        foreach (['100', 'Bounce rate', 'Spam complaints', 'newly suppressed', 'cap', 'Bounce rate is high.', 'Spamhaus'] as $needle) {
            $this->assertStringContainsString($needle, $body);
        }
    }

    public function test_it_lists_a_paused_domain_and_a_listing(): void
    {
        $this->db->query("UPDATE domains SET paused_at = '2026-11-07 10:00:00', paused_reason = 'Bounce rate 9 percent.' WHERE id = 1");
        $this->db->query("INSERT INTO blocklist_checks (zone, listed, return_code, reason, checked_at, first_seen_listed) VALUES ('bl.spamcop.net',1,'127.0.0.2','Sent spam','x','x')");
        $d = (new Digest($this->db, $this->alerts, new WarmUp($this->db, 50, 20000, fn() => $this->now), true, fn() => $this->now))->build();
        $this->assertStringContainsString('example.com', $d['body']);
        $this->assertStringContainsString('Bounce rate 9 percent.', $d['body']);
        $this->assertStringContainsString('bl.spamcop.net', $d['body']);
        $this->assertStringNotContainsString('Spamhaus was skipped', $d['body']);
    }

    public function test_a_blocklist_that_gave_no_answer_is_not_reported_as_clear(): void
    {
        $this->db->query("INSERT INTO blocklist_checks (zone, listed, error, checked_at) VALUES ('bl.spamcop.net',0,'lookup timed out','x')");
        $this->db->query("INSERT INTO blocklist_checks (zone, listed, checked_at) VALUES ('psbl.surriel.com',0,'x')");
        $body = (new Digest($this->db, $this->alerts, new WarmUp($this->db, 50, 20000, fn() => $this->now), true, fn() => $this->now))->build()['body'];
        $this->assertStringContainsString('- bl.spamcop.net: no answer (lookup timed out)', $body);
        $this->assertStringContainsString('- psbl.surriel.com: clear', $body);
    }
}
