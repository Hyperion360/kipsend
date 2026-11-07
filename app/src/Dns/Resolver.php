<?php // app/src/Dns/Resolver.php
namespace App\Dns;

/**
 * A DNS lookup that says what happened. Wraps a callable
 *   (string $name, string $type) => array{status: 'ok'|'nxdomain'|'nodata'|'timeout'|'error', records: list<string>}
 * so tests never touch the network.
 *
 * Record strings by type: A/AAAA/PTR/CNAME give the address or host; TXT gives
 * the string with split chunks joined; MX gives "priority host".
 */
final class Resolver
{
    public const OK = 'ok';
    public const NXDOMAIN = 'nxdomain';
    public const NODATA = 'nodata';
    public const TIMEOUT = 'timeout';
    public const ERROR = 'error';

    private const EFFORT_SECONDS = 3;
    private const CNAME_DEPTH = 8;

    /** @var \Closure(string, string): array{status: string, records: list<string>} */
    private \Closure $lookup;

    public function __construct(?callable $lookup = null)
    {
        $this->lookup = $lookup !== null ? \Closure::fromCallable($lookup) : self::system();
    }

    /**
     * Looks the name up. When the answer is empty, a CNAME on the name is
     * followed (a CNAME-only answer is how delegated records appear).
     *
     * @return array{status: string, records: list<string>}
     */
    public function query(string $name, string $type, int $depth = 0): array
    {
        $name = rtrim(strtolower(trim($name)), '.');
        $type = strtoupper($type);
        $out = ($this->lookup)($name, $type);
        $out = ['status' => $out['status'], 'records' => array_values($out['records'])];
        if ($out['records'] === [] && $type !== 'CNAME' && $depth < self::CNAME_DEPTH
            && ($out['status'] === self::NODATA || $out['status'] === self::OK)) {
            $alias = ($this->lookup)($name, 'CNAME');
            if ($alias['status'] === self::OK && $alias['records'] !== []) {
                return $this->query((string) reset($alias['records']), $type, $depth + 1);
            }
        }
        return $out;
    }

    /** True when the lookup itself failed, so the answer is unknown rather than absent. */
    public static function failed(string $status): bool
    {
        return $status === self::TIMEOUT || $status === self::ERROR;
    }

    /** True when the status means "the name or type is definitely not there". */
    public static function isAbsent(string $status): bool
    {
        return $status === self::NXDOMAIN || $status === self::NODATA;
    }

    /**
     * The default lookup, on dns_get_record. What PHP allows, honestly:
     *  - A non-empty array is a real answer ('ok').
     *  - An empty array means the name exists but has no such record ('nodata').
     *  - false covers NXDOMAIN, SERVFAIL, a dead resolver and a timeout alike,
     *    with no error code. We guess: if it came back slowly it is a
     *    'timeout'; if it was quick we probe a name that always exists, and
     *    when that probe also fails the resolver is broken ('error'), else we
     *    believe 'nxdomain'. SERVFAIL on a quick lookup is therefore reported
     *    as 'nxdomain'; that cannot be told apart from here.
     *  - The 3 second figure is an effort budget measured around the call, not
     *    a socket timeout: the system resolver's own timeout still applies.
     */
    private static function system(): \Closure
    {
        return static function (string $name, string $type): array {
            $kinds = ['A' => DNS_A, 'AAAA' => DNS_AAAA, 'TXT' => DNS_TXT, 'MX' => DNS_MX, 'PTR' => DNS_PTR, 'CNAME' => DNS_CNAME];
            if (!isset($kinds[$type])) return ['status' => self::ERROR, 'records' => []];
            $began = microtime(true);
            $rows = @dns_get_record($name . '.', $kinds[$type]);
            if ($rows === false) {
                if (microtime(true) - $began >= self::EFFORT_SECONDS) return ['status' => self::TIMEOUT, 'records' => []];
                $alive = @dns_get_record('a.root-servers.net.', DNS_A);
                return ['status' => $alive ? self::NXDOMAIN : self::ERROR, 'records' => []];
            }
            $records = [];
            foreach ($rows as $r) {
                if (($r['type'] ?? '') !== $type) continue; // mixed answers can carry the alias rows too
                $records[] = match ($type) {
                    'A' => (string) $r['ip'],
                    'AAAA' => (string) $r['ipv6'],
                    'TXT' => isset($r['entries']) ? implode('', $r['entries']) : (string) $r['txt'],
                    'MX' => $r['pri'] . ' ' . $r['target'],
                    default => (string) $r['target'], // PTR, CNAME
                };
            }
            return ['status' => $records === [] ? self::NODATA : self::OK, 'records' => $records];
        };
    }
}
