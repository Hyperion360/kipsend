<?php // app/src/Provider/ProviderStore.php
namespace App\Provider;
use Kip\Database;

/** Small key/value memory for the setup page. Keys are fixed strings chosen by the callers. */
final class ProviderStore
{
    /** @param callable(string):?string|null $http returns the response body for a URL, or null on any failure */
    public function __construct(private Database $db, private $http = null) {}

    /** Fetches an SNS signing certificate once and keeps it. SnsVerifier already checked the URL. */
    public function cert(string $url): ?string
    {
        if (!SnsVerifier::trustedCertUrl($url)) return null; // defense in depth: never fetch or cache an untrusted URL
        $row = $this->db->one('SELECT pem FROM provider_certs WHERE url = ?', [$url]);
        if ($row !== null) return $row['pem'];
        $pem = $this->fetch($url);
        if ($pem === null || !str_starts_with(ltrim($pem), '-----BEGIN CERTIFICATE-----') || strlen($pem) > 20000) return null;
        $this->db->query('INSERT OR REPLACE INTO provider_certs (url, pem, fetched_at) VALUES (?,?,?)', [$url, $pem, gmdate('Y-m-d H:i:s')]);
        return $pem;
    }

    /** One place that fetches, so tests (and nothing else) can swap the network out. */
    public function fetch(string $url): ?string
    {
        return ($this->http ?? [self::class, 'download'])($url);
    }

    /** Public static so the subscription confirmation in EventsController reuses it. No redirects, short timeout, small cap. */
    public static function download(string $url): ?string
    {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => 65536]);
        $body = curl_exec($c);
        $ok = $body !== false && curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($c);
        return $ok ? (string) $body : null;
    }

    public function record(string $key, string $value): void
    {
        $this->db->query(
            'INSERT INTO provider_status (key, value, updated_at) VALUES (?,?,?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            [$key, mb_strcut(mb_scrub($value, 'UTF-8'), 0, 500, 'UTF-8'), gmdate('Y-m-d H:i:s')]
        );
    }

    /** @return array<string,array{value:string,updated_at:string}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT key, value, updated_at FROM provider_status') as $r) $out[$r['key']] = ['value' => $r['value'], 'updated_at' => $r['updated_at']];
        return $out;
    }
}
