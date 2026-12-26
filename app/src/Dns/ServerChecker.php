<?php // app/src/Dns/ServerChecker.php
namespace App\Dns;

/**
 * Checks that belong to the server, not to any one domain: reverse DNS that
 * matches the HELO name, that name resolving back to the server (forward
 * confirmed), and outbound port 25. Receivers weigh all three heavily.
 */
final class ServerChecker
{
    public const DEFAULT_PROBES = ['gmail-smtp-in.l.google.com:25'];

    /** @var \Closure(string, int, float): bool */
    private \Closure $probe;

    /**
     * @param list<string> $probeHosts "host:port" targets for the port 25 test
     * @param ?callable $probe (host, port, timeoutSeconds) => bool reachable; null uses a real socket
     */
    public function __construct(
        private Resolver $dns,
        private string $serverIp,
        private string $heloName,
        private array $probeHosts = self::DEFAULT_PROBES,
        ?callable $probe = null,
        private \App\Provider\ProviderConfig $provider = new \App\Provider\ProviderConfig(),
    ) {
        $this->probe = $probe !== null ? \Closure::fromCallable($probe) : self::socketProbe();
    }

    /** @return list<CheckResult> */
    public function check(): array
    {
        return [$this->ptr(), $this->forward(), $this->port25()];
    }

    private function ptr(): CheckResult
    {
        $ip = $this->serverIp;
        if ($this->provider->isRelay()) return $this->notNeededWithRelay('ptr', 'this server\'s reverse DNS does not matter');
        $r = $this->dns->query(Records::reverseName($ip), 'PTR');
        if (Resolver::failed($r['status'])) return new CheckResult('ptr', CheckResult::UNKNOWN, "Could not look up the reverse DNS of $ip just now. Try again shortly.");
        $hosts = array_map(fn($h) => rtrim(strtolower($h), '.'), $r['records']);
        $expected = "Ask your hosting provider to set the reverse DNS (PTR) of $ip to {$this->heloName}";
        if ($hosts === []) {
            return new CheckResult('ptr', CheckResult::FAIL, "$ip has no reverse DNS.", $expected);
        }
        if (!in_array(rtrim(strtolower($this->heloName), '.'), $hosts, true)) {
            return new CheckResult('ptr', CheckResult::FAIL, "The reverse DNS of $ip is {$hosts[0]}, not {$this->heloName}.", $expected);
        }
        return new CheckResult('ptr', CheckResult::PASS, "$ip has reverse DNS {$this->heloName}.");
    }

    private function forward(): CheckResult
    {
        $v6 = str_contains($this->serverIp, ':');
        $type = $v6 ? 'AAAA' : 'A';
        $r = $this->dns->query($this->heloName, $type);
        if (Resolver::failed($r['status'])) return new CheckResult('forward_dns', CheckResult::UNKNOWN, "Could not look up {$this->heloName} just now. Try again shortly.");
        $want = @inet_pton($this->serverIp);
        foreach ($r['records'] as $addr) {
            if (@inet_pton($addr) === $want) {
                return new CheckResult('forward_dns', CheckResult::PASS, "{$this->heloName} resolves back to {$this->serverIp}.");
            }
        }
        $msg = $r['records'] === []
            ? "{$this->heloName} has no $type record."
            : "{$this->heloName} resolves to {$r['records'][0]}, not to {$this->serverIp}.";
        return new CheckResult('forward_dns', CheckResult::FAIL, $msg, "{$this->heloName}. $type {$this->serverIp}");
    }

    private function port25(): CheckResult
    {
        if ($this->provider->isRelay()) return $this->notNeededWithRelay('port25', 'this server does not use outbound port 25');
        foreach ($this->probeHosts as $target) {
            [$host, $port] = array_pad(explode(':', $target, 2), 2, '25');
            if (($this->probe)($host, (int) $port, 5.0)) {
                return new CheckResult('port25', CheckResult::PASS, "Outbound port 25 is open (reached $host).");
            }
        }
        return new CheckResult('port25', CheckResult::FAIL,
            'This server cannot connect out on port 25. Many hosting providers block it by default; ask yours to open it.');
    }

    private function notNeededWithRelay(string $check, string $consequence): CheckResult
    {
        [$relay, $sender] = $this->provider->name === 'acs' ? ['Azure', 'Azure'] : ['SES', 'Amazon'];
        return new CheckResult($check, CheckResult::PASS, "Not needed with $relay: $sender sends the mail, so $consequence.");
    }

    private static function socketProbe(): \Closure
    {
        return static function (string $host, int $port, float $timeout): bool {
            $s = @stream_socket_client("tcp://$host:$port", $errno, $errstr, $timeout);
            if ($s === false) return false;
            fclose($s);
            return true;
        };
    }
}
