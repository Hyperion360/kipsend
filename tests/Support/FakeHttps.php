<?php // tests/Support/FakeHttps.php
namespace App\Tests\Support;

/**
 * Stands in for an HTTPS API on 127.0.0.1. A child process given env() sends its requests here through
 * curl's proxy setting and trusts the certificate through -d, so nothing leaves the machine.
 */
final class FakeHttps
{
    /** @var resource */
    private $proc;
    private string $dir;
    private string $proxy;

    /**
     * @param list<string> $hosts names the certificate answers for
     * @param array<string,array{status?:int,headers?:list<string>,body?:string}> $routes by form Action, or "METHOD /path"
     */
    public function __construct(array $hosts, array $routes)
    {
        $this->dir = sys_get_temp_dir() . '/kipsend-https-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        $this->certify($hosts);
        file_put_contents("$this->dir/routes.json", json_encode($routes));
        $this->proc = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/fake-https.php', "$this->dir/server.pem", "$this->dir/routes.json", "$this->dir/requests.log"],
            [1 => ['pipe', 'w'], 2 => ['file', "$this->dir/server.err", 'w']], $pipes);
        // Its address is the first thing it prints, once it is listening.
        $this->proxy = 'http://' . trim((string) fgets($pipes[1]));
    }

    /** A throwaway authority (ca.pem) and a server certificate for $hosts signed by it (server.pem). @param list<string> $hosts */
    private function certify(array $hosts): void
    {
        $names = implode(',', array_map(fn($h) => "DNS:$h", $hosts));
        file_put_contents("$this->dir/openssl.cnf", "[req]\ndistinguished_name=dn\n[dn]\n"
            . "[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign\nsubjectKeyIdentifier=hash\n"
            . "[leaf]\nbasicConstraints=critical,CA:FALSE\nextendedKeyUsage=serverAuth\nsubjectAltName=$names\n"
            . "authorityKeyIdentifier=keyid\nsubjectKeyIdentifier=hash\n");
        $options = ['config' => "$this->dir/openssl.cnf", 'digest_alg' => 'sha256',
            'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $sign = function (string $name, $key, ?\OpenSSLCertificate $ca, $signer, string $extensions, int $serial) use ($options): \OpenSSLCertificate {
            $request = openssl_csr_new(['commonName' => $name], $key, $options);
            return openssl_csr_sign($request, $ca, $signer, 2, ['x509_extensions' => $extensions] + $options, $serial);
        };
        $caKey = openssl_pkey_new($options);
        $ca = $sign('Kipsend test authority', $caKey, null, $caKey, 'ca', 1);
        $key = openssl_pkey_new($options);
        openssl_x509_export($ca, $caPem);
        openssl_x509_export($sign($hosts[0], $key, $ca, $caKey, 'leaf', 2), $certPem);
        openssl_pkey_export($key, $keyPem, null, $options);
        file_put_contents("$this->dir/ca.pem", $caPem);
        file_put_contents("$this->dir/server.pem", $certPem . $keyPem);
    }

    /** @return list<string> PHP options that make a child trust the certificate */
    public function phpOptions(): array
    {
        // Both, because curl takes openssl.cafile first and a machine's php.ini may set it.
        return ['-d', "openssl.cafile=$this->dir/ca.pem", '-d', "curl.cainfo=$this->dir/ca.pem"];
    }

    /** @return array<string,string> the environment that sends a child's HTTPS requests here */
    public function env(): array
    {
        return ['https_proxy' => $this->proxy];
    }

    /** @return list<array{method:string,host:string,path:string,headers:array<string,string>,body:string}> */
    public function requests(): array
    {
        $lines = is_file("$this->dir/requests.log") ? file("$this->dir/requests.log", FILE_IGNORE_NEW_LINES) : [];
        return array_map(fn($l) => json_decode($l, true), $lines);
    }

    public function stop(): void
    {
        proc_terminate($this->proc, 9);
        proc_close($this->proc);
        foreach (glob("$this->dir/*") ?: [] as $f) unlink($f);
        rmdir($this->dir);
    }
}
