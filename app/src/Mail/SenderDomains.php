<?php // app/src/Mail/SenderDomains.php
namespace App\Mail;
use App\Support\Tx;
use Kip\Database;

/**
 * Writes the domains a login on port 587 may send as. The app only writes this file; the root
 * helper (kipsend-apply) turns it into two Postfix tables, one for the envelope sender and one
 * for the From header. A paused domain stays listed: pausing holds back what the app sends.
 */
final class SenderDomains
{
    public const FILE = 'kipsend-sender-domains';

    /** @param bool $needsKey true where this server signs its own mail: with no signing key it would leave unsigned */
    public function __construct(private Database $db, private string $dir, private bool $needsKey) {}

    /** @return array{path:string,count:int,skipped:int,changed:bool} */
    public function write(): array
    {
        $signed = $this->needsKey ? " AND EXISTS (SELECT 1 FROM dkim_keys k WHERE k.domain_id = d.id AND k.status = 'active')" : '';
        // Read and written under the write lock, or a turn-off landing between the two is overwritten by the older list.
        return Tx::run($this->db, function () use ($signed) {
            $names = array_column($this->db->all("SELECT name FROM domains d WHERE d.status = 'active'$signed"), 'name');
            return DomainFile::write($this->dir, self::FILE, $names);
        });
    }
}
