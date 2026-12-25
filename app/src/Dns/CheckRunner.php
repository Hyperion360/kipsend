<?php // app/src/Dns/CheckRunner.php
namespace App\Dns;

use Kip\Database;

/**
 * Runs the checks, stores the latest verdicts, and activates a pending domain
 * once DKIM, SPF, bounce SPF and the bounce MX all pass. The reverse never happens here:
 * a failure on an active domain is recorded but does not deactivate it, since
 * pausing a live sender is a decision for the alerting layer, not a DNS blip.
 */
final class CheckRunner
{
    private const GATE = ['dkim', 'spf', 'spf_bounce', 'bounce_mx'];

    public function __construct(private Database $db, private DomainChecker $domains, private ServerChecker $server) {}

    /** @return array{results: list<CheckResult>, activated: bool}|null null when the domain is unknown */
    public function runDomain(string $name): ?array
    {
        $domain = $this->db->one('SELECT id, name, bounce_domain, status FROM domains WHERE name = ?', [strtolower($name)]);
        if ($domain === null) return null;
        $keys = $this->db->all('SELECT selector, public_key, status FROM dkim_keys WHERE domain_id = ? AND status != ? ORDER BY id', [$domain['id'], 'retired']);
        $results = $this->domains->check($domain, $keys);
        $this->store((int) $domain['id'], $results);

        $activated = false;
        if ($domain['status'] === 'pending') {
            $passed = array_column(array_filter($results, fn($r) => $r->status === CheckResult::PASS), 'name');
            if (array_diff(self::GATE, $passed) === []) {
                $this->db->query("UPDATE domains SET status = 'active' WHERE id = ? AND status = 'pending'", [$domain['id']]);
                $activated = true;
            }
        }
        return ['results' => $results, 'activated' => $activated];
    }

    /** @return list<CheckResult> */
    public function runServer(): array
    {
        $results = $this->server->check();
        $this->store(null, $results);
        return $results;
    }

    /** @param list<CheckResult> $results */
    private function store(?int $domainId, array $results): void
    {
        $now = gmdate('Y-m-d H:i:s');
        \App\Support\Tx::run($this->db, function () use ($results, $domainId, $now) {
            foreach ($results as $r) {
                $this->db->query(
                    'INSERT INTO dns_checks (domain_id, "check", status, message, expected, checked_at) VALUES (?,?,?,?,?,?)
                     ON CONFLICT (COALESCE(domain_id, 0), "check") DO UPDATE SET
                       status = excluded.status, message = excluded.message, expected = excluded.expected, checked_at = excluded.checked_at',
                    [$domainId, $r->name, $r->status, $r->message, $r->expected, $now]
                );
            }
            // MTA-STS can be switched off, and an upsert alone would leave its last verdict showing for good.
            if ($domainId !== null && !in_array('mta_sts', array_column($results, 'name'), true)) {
                $this->db->query('DELETE FROM dns_checks WHERE domain_id = ? AND "check" = ?', [$domainId, 'mta_sts']);
            }
        });
    }
}
