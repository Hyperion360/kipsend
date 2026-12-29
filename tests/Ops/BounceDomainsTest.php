<?php // tests/Ops/BounceDomainsTest.php
namespace App\Tests\Ops;
use App\Mail\BounceDomains;
use App\Ops\Services;

final class BounceDomainsTest extends OpsTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->spool . '/postfix';
    }

    private function add(string $name, string $bounce): void
    {
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES (?,?,'pending','2026-01-01 00:00:00')", [$name, $bounce]);
    }

    public function test_it_writes_one_sorted_unique_lowercase_domain_per_line(): void
    {
        $this->add('zeta.com', 'bounces.zeta.com');
        $this->add('alpha.com', 'Bounces.Alpha.com');
        $this->add('dupe.com', 'bounces.alpha.com');
        $w = (new BounceDomains($this->db, $this->dir))->write();
        $this->assertSame(3, $w['count']);
        $this->assertTrue($w['changed']);
        $this->assertSame("bounces.alpha.com\nbounces.example.com\nbounces.zeta.com\n", file_get_contents($w['path']));
        $this->assertSame('kipsend-bounce-domains', basename($w['path']));
        $this->assertSame(0644, fileperms($w['path']) & 0777);
        $this->assertSame([], glob($this->dir . '/*.tmp*'));
    }

    public function test_an_unchanged_list_leaves_the_file_alone(): void
    {
        $b = new BounceDomains($this->db, $this->dir);
        $path = $b->write()['path'];
        $before = stat($path);
        clearstatcache();
        $w = $b->write();
        $this->assertFalse($w['changed']);
        $this->assertSame($before['ino'], stat($path)['ino']);
    }

    public function test_a_new_domain_changes_the_file(): void
    {
        $b = new BounceDomains($this->db, $this->dir);
        $b->write();
        $this->add('new.com', 'bounces.new.com');
        $w = $b->write();
        $this->assertTrue($w['changed']);
        $this->assertStringContainsString("bounces.new.com\n", (string) file_get_contents($w['path']));
    }

    public function test_unsafe_names_are_skipped_never_written(): void
    {
        foreach (['bad host.com', "evil.com\nroot.com", 'nodots', '-lead.example.com', 'a..b.com', 'x.com kipsend-bounce:', ''] as $i => $bad) {
            $this->add("bad$i.com", $bad);
        }
        $w = (new BounceDomains($this->db, $this->dir))->write();
        $this->assertSame(7, $w['skipped']);
        $this->assertSame("bounces.example.com\n", file_get_contents($w['path']));
    }

    public function test_no_domains_gives_an_empty_file(): void
    {
        $this->db->query('DELETE FROM domains');
        $w = (new BounceDomains($this->db, $this->dir))->write();
        $this->assertSame(0, $w['count']);
        $this->assertSame('', file_get_contents($w['path']));
    }

    public function test_the_hourly_cron_job_writes_it(): void
    {
        $svc = new Services($this->db, ['kipsend' => ['postfix_dir' => $this->dir]], ['clock' => fn() => $this->now]);
        $job = $svc->tasks()['hourly']['bounce_domains'];
        $this->assertSame('1 domains, file rewritten', $job());
        $this->assertSame('1 domains, file unchanged', $job());
        $this->assertFileExists($this->dir . '/kipsend-bounce-domains');
    }

    public function test_the_cron_job_skips_without_a_postfix_dir(): void
    {
        $svc = new Services($this->db, ['kipsend' => []], ['clock' => fn() => $this->now]);
        $this->assertSame('skipped, postfix_dir not set', $svc->tasks()['hourly']['bounce_domains']());
    }
}
