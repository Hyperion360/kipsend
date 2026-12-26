<?php // app/src/Mail/Dmarc/DmarcIngest.php
namespace App\Mail\Dmarc;
use App\Mail\Bounce\DsnIngest;
use App\Support\Tx;
use Kip\Database;

/**
 * Stores a DMARC aggregate report that arrived by mail. The sender is not
 * authenticated: a report is kept only for a domain we have, sent to that
 * domain's bounce host, within a daily budget per domain. Content problems
 * return a reason string. Database failures throw, so the mail can be retried.
 */
final class DmarcIngest
{
    public const MAX_REPORTS_PER_DAY = 50;
    public const MAX_ROWS_PER_DAY = 20000;

    public function __construct(private Database $db, private ?\Closure $clock = null) {}

    /** @return string "recorded" or "ignored: why" */
    public function handle(string $raw, string $recipient): string
    {
        if (strlen($raw) > DsnIngest::MAX_BYTES) return 'ignored: too large';
        $xml = ReportArchive::xml($raw);
        if ($xml === null) return 'ignored: no report';
        $report = ReportParser::parse($xml);
        if ($report === null) return 'ignored: not a report';
        $domain = $this->db->one('SELECT id, bounce_domain FROM domains WHERE name = ?', [$report['domain']]);
        if ($domain === null) return 'ignored: unknown domain';
        $at = strrpos($recipient, '@');
        $host = $at === false ? '' : strtolower(trim(substr($recipient, $at + 1), '<> '));
        if ($host !== strtolower($domain['bounce_domain'])) return 'ignored: wrong bounce host';

        return Tx::run($this->db, fn() => $this->store((int) $domain['id'], $report));
    }

    /** Orders addresses by value: IPv4 before IPv6, each by its bytes. */
    public static function sortKey(string $ip): string
    {
        $bytes = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        return $bytes === false ? '7' . $ip : (strlen($bytes) === 4 ? '4' : '6') . bin2hex($bytes);
    }

    /** Runs inside one write transaction, so two deliveries cannot both pass the checks. */
    private function store(int $domainId, array $report): string
    {
        $key = [$domainId, $report['org_name'], $report['report_id']];
        if ($this->db->one('SELECT 1 FROM dmarc_reports WHERE domain_id = ? AND org_name = ? AND report_id = ?', $key) !== null) return 'ignored: duplicate';

        $now = $this->clock !== null ? ($this->clock)() : time();
        $day = [$domainId, gmdate('Y-m-d H:i:s', $now - 86400)];
        $reports = (int) $this->db->one('SELECT COUNT(*) n FROM dmarc_reports WHERE domain_id = ? AND received_at > ?', $day)['n'];
        if ($reports >= self::MAX_REPORTS_PER_DAY) return 'ignored: daily report limit';
        $rows = (int) $this->db->one('SELECT COUNT(*) n FROM dmarc_rows r JOIN dmarc_reports p ON p.id = r.report_pk WHERE p.domain_id = ? AND p.received_at > ?', $day)['n'];
        if ($rows + count($report['rows']) > self::MAX_ROWS_PER_DAY) return 'ignored: daily row limit';

        $this->db->query(
            'INSERT INTO dmarc_reports (domain_id, org_name, report_id, begin_at, end_at, policy, received_at) VALUES (?,?,?,?,?,?,?)',
            [...$key, gmdate('Y-m-d H:i:s', $report['begin']), gmdate('Y-m-d H:i:s', $report['end']), $report['policy'], gmdate('Y-m-d H:i:s', $now)]
        );
        $pk = (int) $this->db->lastInsertId();
        foreach ($report['rows'] as $r) {
            $this->db->query(
                'INSERT INTO dmarc_rows (report_pk, domain_id, source_ip, source_sort, count, disposition, dkim, spf, header_from) VALUES (?,?,?,?,?,?,?,?,?)',
                [$pk, $domainId, $r['source_ip'], self::sortKey($r['source_ip']), $r['count'], $r['disposition'], $r['dkim'], $r['spf'], $r['header_from']]
            );
        }
        return 'recorded';
    }
}
