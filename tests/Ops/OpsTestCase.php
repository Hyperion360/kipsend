<?php // tests/Ops/OpsTestCase.php
namespace App\Tests\Ops;
use App\Mail\Sendmail;
use App\Ops\{Alerts, Notifier};
use Kip\{App, Database};
use PHPUnit\Framework\TestCase;

/** Shared fixture: in-memory database with every migration, a fixed clock, a spool for alert emails and a fake HTTP client. */
abstract class OpsTestCase extends TestCase
{
    protected Database $db;
    protected App $app;
    protected int $now;
    protected string $spool;
    /** @var list<array{url:string,body:string,headers:array<string,string>,timeout:int}> */
    protected array $posts = [];
    protected bool $webhookFails = false;
    protected Notifier $notifier;
    protected Alerts $alerts;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->now = strtotime('2026-11-07 12:00:00 UTC');
        $this->spool = sys_get_temp_dir() . '/kipsend-ops-' . bin2hex(random_bytes(4));
        mkdir($this->spool);
        putenv('KIPSEND_SPOOL=' . $this->spool);
        $this->app = new App(['env' => 'dev', 'db' => ['dsn' => 'sqlite::memory:'], 'app_dir' => $root . '/app',
            'controller_namespace' => 'App\\Controllers\\', 'views' => $root . '/app/views']);
        $this->db = $this->app->container->make(Database::class);
        foreach (glob($root . '/app/migrations/*.php') as $f) (require $f)->up($this->db);
        $this->db->query("INSERT INTO domains (name, bounce_domain, status, created_at) VALUES ('example.com','bounces.example.com','active','2026-01-01 00:00:00')");
        $this->notifier = $this->makeNotifier(new Sendmail($root . '/bin/fake-sendmail'));
        $this->alerts = new Alerts($this->db, $this->notifier, fn() => $this->now);
    }

    protected function tearDown(): void
    {
        self::rmrf($this->spool);
        putenv('KIPSEND_SPOOL');
    }

    protected function makeNotifier(Sendmail $sendmail, string $email = 'owner@example.net', string $webhook = 'https://ntfy.example.net/kipsend'): Notifier
    {
        return new Notifier($sendmail, $email, 'alerts@mail.example.com', $webhook, function (string $url, string $body, array $headers, int $timeout): int {
            $this->posts[] = compact('url', 'body', 'headers', 'timeout');
            if ($this->webhookFails) throw new \RuntimeException('connection refused');
            return 200;
        }, fn() => $this->now);
    }

    /** @return list<string> alert emails handed to the fake sendmail */
    protected function emails(): array
    {
        $files = glob($this->spool . '/*.eml') ?: [];
        // Names are "<second>-<pid>-<random>": compare the pid as a number, or 10000 sorts before 9999.
        sort($files, SORT_NATURAL);
        // Bodies are quoted-printable; decode so tests can read the text.
        return array_map(fn(string $f) => quoted_printable_decode(preg_replace('/=\r*\n/', '', (string) file_get_contents($f))), $files);
    }

    protected function stamp(int $offsetSeconds = 0): string { return gmdate('Y-m-d H:i:s', $this->now + $offsetSeconds); }

    /** Inserts a message and returns its row id. */
    protected function msg(string $createdAt, string $status = 'delivered', ?int $keyId = null, int $domainId = 1, string $to = 'a@dest.test'): int
    {
        static $n = 0;
        $n++;
        $pid = sprintf('msg_%024d', $n);
        $this->db->query(
            'INSERT INTO messages (public_id, domain_id, api_key_id, message_id, from_email, to_email, subject, status, size, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,100,?,?)',
            [$pid, $domainId, $keyId, "$pid@example.com", 'hi@example.com', $to, 's', $status, $createdAt, $createdAt]
        );
        return (int) $this->db->lastInsertId();
    }

    protected function event(int $messageId, string $kind, ?string $dsn, string $createdAt, string $type = 'hard', int $reputation = 0, ?string $reply = null, string $recipient = 'a@dest.test'): void
    {
        static $q = 0;
        $q++;
        $this->db->query(
            'INSERT INTO message_events (message_id, queue_id, recipient, kind, dsn, smtp_reply, type, reputation, event_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$messageId, "Q$q", $recipient, $kind, $dsn, $reply, $type, $reputation, $createdAt, $createdAt]
        );
    }

    /** $sends messages in the last hours, the first $bounces of them hard-bounced with 5.1.1. */
    protected function traffic(int $sends, int $bounces, int $complaints = 0, ?int $keyId = null, int $domainId = 1): void
    {
        $at = $this->stamp(-600);
        for ($i = 0; $i < $sends; $i++) {
            $id = $this->msg($at, 'delivered', $keyId, $domainId);
            if ($i < $bounces) $this->event($id, 'bounced', '5.1.1', $at);
            elseif ($i < $bounces + $complaints) $this->event($id, 'complaint', null, $at);
        }
    }

    private static function rmrf(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (in_array(basename($f), ['.', '..'], true)) continue;
            is_dir($f) ? self::rmrf($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}
