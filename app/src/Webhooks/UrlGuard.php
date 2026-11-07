<?php // app/src/Webhooks/UrlGuard.php
namespace App\Webhooks;
use Kip\App;

/**
 * Decides whether an endpoint URL may be called. An admin-supplied URL is a
 * way to make this server send requests, so it must never reach the machine's
 * own services or the private network. The check runs when a webhook is saved
 * and again before every delivery, and the delivery connects to the exact
 * address that passed (check() returns it), so a DNS answer that changes
 * between the two cannot redirect the request.
 */
final class UrlGuard
{
    private const V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];
    private const V6 = [
        '::/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16',
        'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /** @var (\Closure(string):list<string>)|null */
    private $resolver;

    /**
     * @param (\Closure(string):list<string>)|null $resolver host name to its IP addresses; tests inject one
     * @param bool $allowInternal operator opt-in for the alert POST: private and reserved addresses and plain http
     *        are accepted (a self-hosted push service on the same network). Webhooks never set it.
     */
    public function __construct(private ?App $app = null, $resolver = null, private bool $allowInternal = false)
    {
        $this->resolver = $resolver;
    }

    /** @return array{error:?string,ip:?string} the address to connect to when error is null */
    public function check(string $url): array
    {
        $fail = static fn (string $why): array => ['error' => $why, 'ip' => null];
        if (strlen($url) > 500) return $fail('The URL is longer than 500 characters.');
        $p = parse_url($url);
        if ($p === false || !isset($p['scheme'], $p['host'])) return $fail('That does not look like a full URL, such as https://example.com/hooks.');
        $scheme = strtolower($p['scheme']);
        if ($scheme !== 'https' && !($scheme === 'http' && ($this->allowInternal || $this->httpAllowed()))) {
            return $fail('The URL must start with https://.');
        }
        if (isset($p['user']) || isset($p['pass'])) return $fail('The URL must not contain a user name or password.');
        if (isset($p['port']) && ($p['port'] < 1 || $p['port'] > 65535)) return $fail('The port is not valid.');

        $host = strtolower(trim($p['host'], '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->allowInternal || self::isPublic($host) ? ['error' => null, 'ip' => $host] : $fail('That address is private or reserved, so it cannot be called.');
        }
        // The last label must contain a letter: it keeps number-only tricks such as
        // 2130706433 or 0x7f.1 from being read as an address by the system resolver.
        if (preg_match('/^(?=.{1,253}$)([a-z0-9-]+\.)*[a-z][a-z0-9-]*$/', $host) !== 1) {
            return $fail('The host name is not valid. Use a plain host name such as hooks.example.com.');
        }
        $ips = ($this->resolver ?? self::systemResolver(...))($host);
        if ($ips === []) return $fail("The host name $host could not be resolved.");
        foreach ($ips as $ip) {
            // Every answer must be public: one private record is enough to refuse.
            if (!$this->allowInternal && !self::isPublic($ip)) return $fail("$host points to a private or reserved address, so it cannot be called.");
        }
        return ['error' => null, 'ip' => $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) return false;
        // IPv4 written in IPv6 form (::ffff:a.b.c.d) is judged as the IPv4 address it carries.
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) $bin = substr($bin, 12);
        foreach (strlen($bin) === 4 ? self::V4 : self::V6 as $cidr) {
            if (self::inRange($bin, $cidr)) return false;
        }
        return true;
    }

    private static function inRange(string $bin, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $netBin = inet_pton($net);
        $bits = (int) $bits;
        $whole = intdiv($bits, 8);
        if (substr($bin, 0, $whole) !== substr((string) $netBin, 0, $whole)) return false;
        $rest = $bits % 8;
        if ($rest === 0) return true;
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($bin[$whole]) & $mask) === (ord($netBin[$whole]) & $mask);
    }

    private function httpAllowed(): bool
    {
        return (bool) ($this->app?->config('kipsend', [])['webhooks_allow_http'] ?? false);
    }

    /** @return list<string> */
    private static function systemResolver(string $host): array
    {
        $out = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            $out[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }
        $out = array_values(array_filter($out));
        if ($out === []) $out = @gethostbynamel($host) ?: [];
        return $out;
    }
}
