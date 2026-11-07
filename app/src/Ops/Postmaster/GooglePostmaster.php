<?php // app/src/Ops/Postmaster/GooglePostmaster.php
namespace App\Ops\Postmaster;
use App\Ops\Alerts;
use Kip\Database;

/**
 * Pulls Gmail's view of each active sending domain from the Postmaster Tools
 * API (v1 trafficStats): domain and IP reputation, the user-reported spam
 * ratio, SPF/DKIM/DMARC success and delivery errors. Gmail has no complaint
 * feed, so this is the only direct signal of how Gmail sees us.
 *
 * Off unless all three credentials are set. A domain not registered in
 * Postmaster Tools answers 403 or 404 and is skipped, not an error.
 */
final class GooglePostmaster
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const API_BASE = 'https://gmailpostmastertools.googleapis.com';
    // Confirmed in Google's v1 reference: GET /v1/{parent=domains/*}/trafficStats, scope postmaster.readonly.
    public const TRAFFIC_STATS_PATH = '/v1/domains/%s/trafficStats';
    public const WARN_SPAM_RATE = 0.001;  // Gmail asks senders to stay under 0.1 percent
    public const FAIL_SPAM_RATE = 0.003;  // and says 0.3 percent is where delivery suffers
    private const LOOKBACK_DAYS = 7;      // data arrives late and has gaps; re-reading a week fills them
    private const RANK = ['BAD' => 0, 'LOW' => 1, 'MEDIUM' => 2, 'HIGH' => 3];

    /** @var \Closure */
    private \Closure $http;
    /** @var \Closure(): int */
    private \Closure $clock;
    private StatsStore $store;

    /** @param callable $http (method, url, headers, body, timeout) => ['status','body','error'] */
    public function __construct(
        private Database $db,
        private Alerts $alerts,
        callable $http,
        private string $clientId,
        private string $clientSecret,
        private string $refreshToken,
        ?callable $clock = null,
    ) {
        $this->http = \Closure::fromCallable($http);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : time(...);
        $this->store = new StatsStore($db, $this->clock);
    }

    public function configured(): bool
    {
        return $this->clientId !== '' && $this->clientSecret !== '' && $this->refreshToken !== '';
    }

    /** @return string a short note for the job log */
    public function run(): string
    {
        if (!$this->configured()) return 'skipped: not configured';
        $domains = array_column($this->db->all("SELECT name FROM domains WHERE status = 'active' ORDER BY id"), 'name');
        if ($domains === []) return 'no active domains';
        $token = $this->accessToken();
        $saved = 0;
        $missing = 0;
        $errors = [];
        foreach ($domains as $domain) {
            try {
                $days = $this->fetchDomain($token, $domain);
            } catch (\Throwable $e) {
                $errors[] = "$domain: " . $e->getMessage();
                continue;
            }
            if ($days === null) { $missing++; continue; }
            foreach ($days as $s) { $this->save($domain, $s); $saved++; }
            if ($days !== []) $this->alert($domain, $days[array_key_last($days)]);
        }
        if ($errors !== []) throw new \RuntimeException(implode('; ', $errors));
        return "$saved days stored" . ($missing > 0 ? ", $missing domains not registered in Postmaster Tools" : '');
    }

    private function accessToken(): string
    {
        $r = ($this->http)('POST', self::TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query([
            'client_id' => $this->clientId, 'client_secret' => $this->clientSecret,
            'refresh_token' => $this->refreshToken, 'grant_type' => 'refresh_token',
        ]), 15);
        $j = json_decode($r['body'], true);
        if ($r['error'] !== null || $r['status'] !== 200 || !is_array($j) || !is_string($j['access_token'] ?? null)) {
            // Never echo the reply: it could hold credentials. The status is enough to act on.
            throw new \RuntimeException('Google refused the refresh token (HTTP ' . $r['status'] . '). Create a new one and set KIPSEND_GPT_REFRESH_TOKEN.');
        }
        return $j['access_token'];
    }

    /**
     * @return list<array<string,mixed>>|null trafficStats entries oldest first; null when the domain is not registered
     */
    private function fetchDomain(string $token, string $domain): ?array
    {
        $start = ($this->clock)() - self::LOOKBACK_DAYS * 86400;
        $out = [];
        $page = '';
        for ($i = 0; $i < 3; $i++) {
            $q = http_build_query([
                'startDate.year' => (int) gmdate('Y', $start), 'startDate.month' => (int) gmdate('n', $start), 'startDate.day' => (int) gmdate('j', $start),
                'pageSize' => 30,
            ] + ($page !== '' ? ['pageToken' => $page] : []));
            $r = ($this->http)('GET', self::API_BASE . sprintf(self::TRAFFIC_STATS_PATH, rawurlencode($domain)) . '?' . $q, ['Authorization: Bearer ' . $token, 'Accept: application/json'], null, 20);
            if ($r['error'] !== null) throw new \RuntimeException($r['error']);
            if (in_array($r['status'], [403, 404], true)) return null;
            $j = json_decode($r['body'], true);
            if ($r['status'] !== 200 || !is_array($j)) throw new \RuntimeException('Postmaster Tools answered HTTP ' . $r['status']);
            foreach ($j['trafficStats'] ?? [] as $s) {
                if (is_array($s) && preg_match('~/trafficStats/(\d{8})$~', (string) ($s['name'] ?? '')) === 1) $out[] = $s;
            }
            $page = (string) ($j['nextPageToken'] ?? '');
            if ($page === '') break;
        }
        usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
        return $out;
    }

    /** @param array<string,mixed> $s */
    private function save(string $domain, array $s): void
    {
        preg_match('~/trafficStats/(\d{4})(\d{2})(\d{2})$~', $s['name'], $m);
        $this->store->save('google', $domain, "$m[1]-$m[2]-$m[3]", [
            'spam_rate' => self::num($s['userReportedSpamRatio'] ?? null),
            'domain_reputation' => isset($s['domainReputation']) ? (string) $s['domainReputation'] : null,
            'ip_reputation' => self::worstIp($s['ipReputations'] ?? []),
            'auth_dkim' => self::num($s['dkimSuccessRatio'] ?? null),
            'auth_spf' => self::num($s['spfSuccessRatio'] ?? null),
            'auth_dmarc' => self::num($s['dmarcSuccessRatio'] ?? null),
        ], $s);
    }

    /** @param array<string,mixed> $s the newest day with data */
    private function alert(string $domain, array $s): void
    {
        $rep = (string) ($s['domainReputation'] ?? '');
        $spam = self::num($s['userReportedSpamRatio'] ?? null);
        $state = Alerts::OK;
        if ($rep === 'BAD' || ($spam !== null && $spam >= self::FAIL_SPAM_RATE)) $state = Alerts::FAIL;
        elseif ($rep === 'LOW' || ($spam !== null && $spam > self::WARN_SPAM_RATE)) $state = Alerts::WARN;
        $facts = 'Gmail reputation for ' . $domain . ': ' . ($rep !== '' ? $rep : 'no rating yet')
            . '. Spam reports: ' . ($spam === null ? 'no data' : round($spam * 100, 3) . ' percent of inboxed mail (Gmail wants under 0.1)') . '.';
        $detail = $state === Alerts::OK ? $facts
            : "$facts\nGmail is likely to filter or reject more of our mail until this recovers.\n"
              . "Find which API key or message type caused it before sending more (see docs/blocklist-runbook.md, Diagnose First).";
        $this->alerts->report("postmaster:google:$domain", $state, "Gmail reputation for $domain", $detail);
    }

    /** @param mixed $ips */
    private static function worstIp(mixed $ips): ?string
    {
        $worst = null;
        foreach (is_array($ips) ? $ips : [] as $ip) {
            $r = (string) ($ip['reputation'] ?? '');
            if (isset(self::RANK[$r]) && ($worst === null || self::RANK[$r] < self::RANK[$worst])) $worst = $r;
        }
        return $worst;
    }

    private static function num(mixed $v): ?float { return is_numeric($v) ? (float) $v : null; }
}
