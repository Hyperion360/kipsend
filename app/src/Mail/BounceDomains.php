<?php // app/src/Mail/BounceDomains.php
namespace App\Mail;
use App\Support\Tx;
use Kip\Database;

/**
 * Writes the list of bounce domains (one per sending domain). Postfix has to
 * accept mail for each of them before a receiving server can send a bounce
 * report back. The app only writes this file; the root helper (kipsend-apply)
 * checks every line again, turns it into Postfix's routing map and reloads Postfix.
 */
final class BounceDomains
{
    public const FILE = 'kipsend-bounce-domains';

    public function __construct(private Database $db, private string $dir) {}

    public function path(): string { return DomainFile::path($this->dir, self::FILE); }

    /** @return array{path:string,count:int,skipped:int,changed:bool} */
    public function write(): array
    {
        // Under the write lock, or an older list read by a slower run could replace a newer one.
        return Tx::run($this->db, fn () => DomainFile::write($this->dir, self::FILE,
            array_column($this->db->all('SELECT bounce_domain FROM domains'), 'bounce_domain')));
    }
}
