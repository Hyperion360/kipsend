<?php // app/src/Dns/DkimKeys.php
namespace App\Dns;

use App\Ops\ApplyRequest;
use Kip\Database;

/**
 * DKIM key lifecycle. Private keys live in files (0600) in the configured
 * directory; the database holds only their path and the public half.
 *
 * Rotation: generate a new key (it starts 'pending'), publish its DNS record,
 * then activate it. Activating switches signing to the new key and marks the
 * old one 'retired'; keep the old DNS record up for a few days so mail still in
 * flight can be verified, then delete it.
 *
 * The KeyTable and SigningTable files are written but never loaded here:
 * reloading the signer is the deploy script's job. The signer runs as the same
 * user as the app, so keys stay 0600 and the directory 0700 with no extra grants.
 */
final class DkimKeys
{
    public function __construct(private Database $db, private string $dir) {}

    public static function defaultSelector(?int $now = null): string
    {
        return 'ks' . gmdate('Ym', $now ?? time());
    }

    /** The full TXT value for a stored public key (base64 body). */
    public static function txtValue(string $publicKey): string
    {
        return 'v=DKIM1; k=rsa; p=' . $publicKey;
    }

    /** @return list<string> the value cut into pieces of at most 255 characters, as DNS requires per string */
    public static function chunks(string $txt): array
    {
        return str_split($txt, 255);
    }

    /** @return array{selector: string, host: string, txt: string, path: string} */
    public function generate(int $domainId, string $domain, ?string $selector = null): array
    {
        $selector = strtolower($selector ?? self::defaultSelector());
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/D', $selector)) {
            throw new \InvalidArgumentException("Invalid selector: $selector");
        }
        if ($this->db->one('SELECT id FROM dkim_keys WHERE domain_id = ? AND selector = ?', [$domainId, $selector]) !== null) {
            throw new \RuntimeException("Selector $selector already exists for $domain. Pick another with the selector argument.");
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('OpenSSL could not generate a key: ' . openssl_error_string());
        }
        $details = openssl_pkey_get_details($key);
        $public = trim(preg_replace('/-----[A-Z ]+-----|\s+/', '', $details['key']));

        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the DKIM directory.');
        }
        $path = rtrim($this->dir, '/') . '/' . $domain . '.' . $selector . '.private';

        // The row goes in first: the unique (domain, selector) index is the real guard against
        // two generates racing for one selector. Only the winner reaches the file write.
        try {
            $this->db->query(
                "INSERT INTO dkim_keys (domain_id, selector, private_key_path, public_key, status, created_at) VALUES (?,?,?,?,'pending',?)",
                [$domainId, $selector, $path, $public, gmdate('Y-m-d H:i:s')]
            );
        } catch (\PDOException $e) {
            throw new \RuntimeException("Selector $selector already exists for $domain. Pick another with the selector argument.", 0, $e);
        }
        $rowId = (int) $this->db->lastInsertId();

        // Exclusive create ('x') fails if anything is at the path, a symlink included, so an
        // existing key file is never overwritten or followed. umask makes it 0600 from the start.
        $old = umask(0177);
        try {
            $fh = @fopen($path, 'x');
            $ok = $fh !== false && fwrite($fh, $pem) === strlen($pem) && fclose($fh);
        } finally { umask($old); }
        if (!$ok) {
            $this->db->query('DELETE FROM dkim_keys WHERE id = ?', [$rowId]);
            if ($fh !== false) @unlink($path); // ours: we created it, and the write did not finish
            throw new \RuntimeException($fh === false
                ? "A key file already exists at $path. It was left untouched; pick another selector."
                : 'Cannot write the private key file.');
        }
        return ['selector' => $selector, 'host' => "$selector._domainkey.$domain", 'txt' => self::txtValue($public), 'path' => $path];
    }

    /** Makes a pending key the signing key; the previous active key becomes retired. */
    public function activate(int $domainId, string $selector): void
    {
        $key = $this->db->one('SELECT id, status FROM dkim_keys WHERE domain_id = ? AND selector = ?', [$domainId, strtolower($selector)]);
        if ($key === null) throw new \RuntimeException("No key with selector $selector for this domain.");
        if ($key['status'] === 'retired') throw new \RuntimeException("Key $selector is retired and cannot be activated again.");
        $now = gmdate('Y-m-d H:i:s');
        \App\Support\Tx::run($this->db, function () use ($domainId, $key, $now) {
            $this->db->query("UPDATE dkim_keys SET status = 'retired' WHERE domain_id = ? AND status = 'active' AND id != ?", [$domainId, $key['id']]);
            $this->db->query("UPDATE dkim_keys SET status = 'active', activated_at = COALESCE(activated_at, ?) WHERE id = ?", [$now, $key['id']]);
        });
    }

    /**
     * For a domain that may send and has no key signing: switches its newest pending key on. A
     * domain left without one sends unsigned. The signer tables are written every time, so tables
     * missed by an earlier run or a bare dkim:activate are filled in too.
     */
    public function startSigning(int $domainId): void
    {
        $this->db->query(
            "UPDATE dkim_keys SET status = 'active', activated_at = ? WHERE id =
                 (SELECT id FROM dkim_keys WHERE domain_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1)
             AND NOT EXISTS (SELECT 1 FROM dkim_keys WHERE domain_id = ? AND status = 'active')",
            [gmdate('Y-m-d H:i:s'), $domainId, $domainId]
        );
        $this->writeConfig();
    }

    /** @return list<array<string, mixed>> */
    public function forDomain(int $domainId): array
    {
        return $this->db->all('SELECT * FROM dkim_keys WHERE domain_id = ? ORDER BY id', [$domainId]);
    }

    /**
     * Writes KeyTable and SigningTable for every active key, each by writing a
     * temp file and renaming it over the old one so the signer never reads half a file.
     *
     * @return array{key_table: string, signing_table: string}
     */
    public function writeConfig(): array
    {
        $rows = $this->db->all(
            "SELECT d.name AS domain, k.selector, k.private_key_path FROM dkim_keys k
             JOIN domains d ON d.id = k.domain_id WHERE k.status = 'active' ORDER BY d.name"
        );
        $keyTable = '';
        $signingTable = '';
        foreach ($rows as $r) {
            $id = "{$r['selector']}._domainkey.{$r['domain']}";
            $keyTable .= "$id {$r['domain']}:{$r['selector']}:{$r['private_key_path']}\n";
            $signingTable .= "*@{$r['domain']} $id\n";
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the DKIM directory.');
        }
        $paths = ['key_table' => rtrim($this->dir, '/') . '/KeyTable', 'signing_table' => rtrim($this->dir, '/') . '/SigningTable'];
        self::atomicWrite($paths['key_table'], $keyTable);
        self::atomicWrite($paths['signing_table'], $signingTable);
        ApplyRequest::after($this->dir);
        return $paths;
    }

    private static function atomicWrite(string $path, string $content): void
    {
        $tmp = $path . '.tmp' . getmypid();
        if (file_put_contents($tmp, $content) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write $path.");
        }
    }
}
