<?php // app/src/Dns/CheckRunner.php
namespace App\Dns;

use Kip\Database;

/**
 * Runs the checks, stores the latest verdicts, and activates a pending domain
 * once DKIM, SPF, bounce SPF and the bounce MX all pass, switching its DKIM key on
 * so that it sends signed. The reverse never happens here:
 * a failure on an active domain is recorded but does not deactivate it, since
 * pausing a live sender is a decision for the alerting layer, not a DNS blip.
 */
final class CheckRunner
{
    private const GATE = ['dkim', 'spf', 'spf_bounce', 'bounce_mx'];

    /** @param ?\Closure $sendersChanged run after anything that may change which domains can send */
    public function __construct(private Database $db, private DomainChecker $domains, private ServerChecker $server, private DkimKeys $keys, private ?\Closure $sendersChanged = null) {}

    /** @return array{results: list<CheckResult>, activated: bool}|null null when the domain is unknown */
    public function runDomain(string $name): ?array
    {
        $domain = $this->db->one('SELECT id, name, bounce_domain, status FROM domains WHERE name = ?', [strtolower($name)]);
        if ($domain === null) return null;
        $keys = $this->db->all('SELECT selector, public_key, status FROM dkim_keys WHERE domain_id = ? AND status != ? ORDER BY id', [$domain['id'], 'retired']);
        $results = $this->domains->check($domain, $keys);
        $this->store((int) $domain['id'], $results);

        $passed = array_column(array_filter($results, fn($r) => $r->status === CheckResult::PASS), 'name');
        $activates = $domain['status'] === 'pending' && array_diff(self::GATE, $passed) === [];
        // The key goes on before the domain does, so a failed table write leaves the domain unable to send.
        if (($activates || $domain['status'] === 'active') && in_array('dkim', $passed, true)) $this->startSigning((int) $domain['id']);
        if ($activates) $this->db->query("UPDATE domains SET status = 'active' WHERE id = ? AND status = 'pending'", [$domain['id']]);
        $this->sendersChanged?->__invoke();
        return ['results' => $results, 'activated' => $activates];
    }

    /**
     * Activates a domain by hand, whatever its checks say, as long as there is a key to sign
     * with. Signing goes on before the status flips: a domain that may send has to sign.
     *
     * @return ?string why it was not activated, or null once it is active
     */
    public function activate(int $domainId): ?string
    {
        $domain = $this->db->one(
            "SELECT name, EXISTS (SELECT 1 FROM dkim_keys k WHERE k.domain_id = d.id AND k.status != 'retired') AS has_key
               FROM domains d WHERE d.id = ?",
            [$domainId]
        );
        if ($domain === null) return 'That domain no longer exists.';
        if (!$domain['has_key'] && $this->domains->signsLocally()) {
            return "{$domain['name']} has no DKIM key, so its mail would go out unsigned. Generate a key and publish its record first.";
        }
        $this->startSigning($domainId);
        $this->db->query("UPDATE domains SET status = 'active' WHERE id = ?", [$domainId]);
        $this->sendersChanged?->__invoke();
        return null;
    }

    /** A relay signs with its own keys, so only a server that delivers its own mail has one to switch on. */
    public function startSigning(int $domainId): void
    {
        if ($this->domains->signsLocally()) $this->keys->startSigning($domainId);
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
            // MTA-STS can be switched off and a waiting DKIM key can be switched on. Either way the check stops
            // being made, and an upsert alone would leave its last verdict showing for good.
            if ($domainId !== null) {
                foreach (array_diff(['mta_sts', 'dkim_next'], array_column($results, 'name')) as $gone) {
                    $this->db->query('DELETE FROM dns_checks WHERE domain_id = ? AND "check" = ?', [$domainId, $gone]);
                }
            }
        });
    }
}
