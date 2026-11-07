<?php // app/src/Dns/Rotation.php
namespace App\Dns;
use Kip\Database;

/**
 * The two steps of a DKIM key change, with the safety rules in one place so the
 * dashboard cannot skip them: a new key is only generated when none is waiting,
 * and it only starts signing once its record is live in DNS.
 */
final class Rotation
{
    public function __construct(private Database $db, private DkimKeys $keys, private ?CheckRunner $runner) {}

    /** @return array{ok:bool,message:string} */
    public function generate(int $domainId): array
    {
        $d = $this->db->one('SELECT id, name FROM domains WHERE id = ?', [$domainId]);
        if ($d === null) return self::no('That domain no longer exists.');
        foreach ($this->keys->forDomain($domainId) as $k) {
            if ($k['status'] === 'pending') return self::no("A new key ({$k['selector']}) is already waiting. Publish its record and activate it first.");
        }
        $base = DkimKeys::defaultSelector();
        foreach ([$base, ...array_map(fn(string $s) => $base . $s, ['b', 'c', 'd', 'e'])] as $selector) {
            try {
                $k = $this->keys->generate($domainId, $d['name'], $selector);
            } catch (\RuntimeException $e) {
                // Only a taken selector is worth another try (several keys in one month).
                if (str_contains($e->getMessage(), 'already exists')) continue;
                return self::no($e->getMessage());
            }
            // The old verdict for a key that no longer exists must not linger.
            $this->db->query('DELETE FROM dns_checks WHERE domain_id = ? AND "check" = ?', [$domainId, 'dkim_next']);
            return ['ok' => true, 'message' => "A new key ({$k['selector']}) was created. Publish the TXT record below, then press Check Now."];
        }
        return self::no('Too many keys were created this month. Try again next month.');
    }

    /** @return array{ok:bool,message:string} */
    public function activate(int $domainId): array
    {
        $d = $this->db->one('SELECT id, name FROM domains WHERE id = ?', [$domainId]);
        if ($d === null) return self::no('That domain no longer exists.');
        $active = null;
        $pending = null;
        foreach ($this->keys->forDomain($domainId) as $k) {
            if ($k['status'] === 'active') $active = $k;
            if ($k['status'] === 'pending') $pending = $k;
        }
        if ($pending === null) return self::no('There is no new key waiting. Generate one first.');
        if ($this->runner === null) return self::no('The server address and name are not configured, so the record cannot be checked yet.');

        // A fresh look, not the last stored verdict: the record may have been removed since.
        $this->runner->runDomain($d['name']);
        $check = $active === null ? 'dkim' : 'dkim_next';
        $row = $this->db->one('SELECT status, message FROM dns_checks WHERE domain_id = ? AND "check" = ?', [$domainId, $check]);
        if ($row === null || $row['status'] !== CheckResult::PASS) {
            return self::no('The new key is not live in DNS yet, so it was not activated. ' . ($row['message'] ?? 'No check result was recorded.'));
        }
        $this->keys->activate($domainId, $pending['selector']);
        if ($active !== null) {
            // The new key now answers the main check; drop the old verdict and promote the passing one.
            \App\Support\Tx::beginWrite($this->db);
            try {
                $this->db->query('DELETE FROM dns_checks WHERE domain_id = ? AND "check" = ?', [$domainId, 'dkim']);
                $this->db->query('UPDATE dns_checks SET "check" = ? WHERE domain_id = ? AND "check" = ?', ['dkim', $domainId, 'dkim_next']);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }
        }
        $this->keys->writeConfig();
        return ['ok' => true, 'message' => "{$pending['selector']} is now the signing key. The signer reads its new tables the next time it is reloaded. Keep the old DKIM record published for a few days, then delete it."];
    }

    /** @return array{ok:bool,message:string} */
    private static function no(string $why): array { return ['ok' => false, 'message' => $why]; }
}
