<?php // tests/Bounce/BounceTestCase.php
namespace App\Tests\Bounce;
use App\Mail\Bounce\{LogParser, LogProcessor};
use App\Mail\Suppressions;
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

/** Shared fixture: an in-memory app database with all migrations and one domain. */
abstract class BounceTestCase extends TestCase
{
    protected App $app;
    protected Database $db;
    protected Suppressions $suppress;
    protected LogProcessor $processor;
    protected LogParser $parser;

    protected function setUp(): void
    {
        $this->app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => dirname(__DIR__, 2) . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => dirname(__DIR__, 2) . '/app/views']);
        $this->db = $this->app->container->make(Database::class);
        foreach (glob(dirname(__DIR__, 2) . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->suppress = new Suppressions($this->db);
        $this->processor = new LogProcessor($this->db, $this->suppress);
        $this->parser = new LogParser(strtotime('2026-11-08 00:00:00 UTC'));
    }

    protected static function pid(int $n): string { return sprintf('msg_%024d', $n); }

    /** Inserts a queued message and returns its public id. */
    protected function message(int $n, string $to, string $status = 'queued'): string
    {
        $pid = self::pid($n);
        $this->db->query(
            'INSERT INTO messages (public_id, domain_id, message_id, from_email, to_email, subject, status, size, created_at, updated_at)
             VALUES (?,1,?,?,?,?,?,100,?,?)',
            [$pid, $pid . '@example.com', 'hi@example.com', $to, 's', $status, '2026-11-07 08:00:00', '2026-11-07 08:00:00']
        );
        return $pid;
    }

    /** @param list<string> $lines */
    protected function feed(array $lines): array
    {
        $events = [];
        foreach ($lines as $l) array_push($events, ...$this->parser->parse($l));
        return $this->processor->process($events);
    }

    protected function statusOf(string $pid): string
    {
        return $this->db->one('SELECT status FROM messages WHERE public_id = ?', [$pid])['status'];
    }

    protected function rows(string $table): int
    {
        return (int) $this->db->one("SELECT COUNT(*) AS n FROM $table")['n'];
    }

    protected static function qmgr(string $qid, string $pid, string $ts = 'Nov  7 09:00:00'): string
    {
        return "$ts mail1 postfix/qmgr[1]: $qid: from=<bounce+$pid@bounces.example.com>, size=1000, nrcpt=1 (queue active)";
    }

    protected static function smtp(string $qid, string $to, string $dsn, string $status, string $reply, string $ts = 'Nov  7 09:00:01'): string
    {
        return "$ts mail1 postfix/smtp[2]: $qid: to=<$to>, relay=mx.dest.test[192.0.2.1]:25, delay=1, delays=0.1/0/0.5/0.4, dsn=$dsn, status=$status ($reply)";
    }
}
