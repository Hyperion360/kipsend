<?php // app/src/Ops/Digest.php
namespace App\Ops;
use Kip\Database;

/** The once-a-day summary email. Short, plain, no secrets. */
final class Digest
{
    public function __construct(
        private Database $db, private Alerts $alerts, private WarmUp $warmUp, private bool $usesSpamhaus,
        private ?\Closure $clock = null,
        /** @var array{google?:bool,snds?:bool} which reputation pulls are switched on */
        private array $reputationOn = [],
    ) {}

    /** @return array{subject:string,body:string} */
    public function build(): array
    {
        $now = ($this->clock ?? time(...))();
        $since = gmdate('Y-m-d H:i:s', $now - 86400);
        $m = RateWindow::measure($this->db, null, null, $since);
        $ev = [];
        foreach ($this->db->all("SELECT kind, COUNT(*) AS n FROM message_events WHERE created_at >= ? GROUP BY kind", [$since]) as $r) $ev[$r['kind']] = (int) $r['n'];
        $sup = (int) $this->db->one('SELECT COUNT(*) AS n FROM suppressions WHERE created_at >= ?', [$since])['n'];
        $rate = $m['sends'] > 0 ? round($m['bounces'] / $m['sends'] * 100, 2) : 0;

        $lines = ['Kipsend, last 24 hours', ''];
        $lines[] = "Sent: {$m['sends']}";
        $lines[] = 'Delivered: ' . ($ev['sent'] ?? 0);
        $lines[] = 'Bounced: ' . ($ev['bounced'] ?? 0) . " ($rate percent of sends were hard bounces that count against us)";
        $lines[] = 'Deferred (receiver asked us to retry): ' . ($ev['deferred'] ?? 0);
        $lines[] = 'Spam complaints: ' . ($ev['complaint'] ?? 0);
        $lines[] = "Addresses newly suppressed: $sup";
        $w = $this->warmUp->status();
        $lines[] = 'Daily cap: ' . ($w['cap'] === null ? 'off' : "{$w['cap']} (used today: {$w['used_today']})");

        $lines[] = '';
        $lines[] = 'Open problems';
        $open = $this->alerts->open();
        if ($open === []) $lines[] = 'None.';
        foreach ($open as $a) $lines[] = '- ' . strtoupper($a['state']) . ' ' . $a['key'] . ' (since ' . $a['since'] . '): ' . strtok($a['detail'], "\n");

        $lines[] = '';
        $lines[] = 'Blocklists';
        $lists = $this->db->all('SELECT zone, listed, reason, error FROM blocklist_checks ORDER BY zone');
        if ($lists === []) $lines[] = 'Not checked yet.';
        foreach ($lists as $l) {
            $lines[] = '- ' . $l['zone'] . ': ' . match (Blocklists::state($l)) {
                'listed' => 'LISTED, ' . $l['reason'],
                'unknown' => 'no answer (' . $l['error'] . ')',
                default => 'clear',
            };
        }
        if (!$this->usesSpamhaus) $lines[] = '- Spamhaus: not checked. Set spamhaus_dqs_key to include it (public resolvers are refused by that list).';

        array_push($lines, '', 'Reputation signals', ...$this->reputation());

        $lines[] = '';
        $lines[] = 'DNS checks that need attention';
        $dns = $this->db->all(
            "SELECT COALESCE(d.name, 'server') AS scope, c.\"check\" AS name, c.status, c.message FROM dns_checks c LEFT JOIN domains d ON d.id = c.domain_id
             WHERE c.status != 'pass' AND (d.id IS NULL OR d.status = 'active') ORDER BY scope, name"
        );
        if ($dns === []) $lines[] = 'None.';
        foreach ($dns as $c) $lines[] = "- {$c['scope']} {$c['name']} ({$c['status']}): {$c['message']}";

        $lines[] = '';
        $lines[] = 'Paused sending';
        $paused = [];
        foreach ($this->db->all('SELECT name, paused_reason FROM domains WHERE paused_at IS NOT NULL') as $r) $paused[] = "- Domain {$r['name']}: {$r['paused_reason']}";
        foreach ($this->db->all('SELECT name, paused_reason FROM api_keys WHERE paused_at IS NOT NULL AND revoked_at IS NULL') as $r) $paused[] = "- API key {$r['name']}: {$r['paused_reason']}";
        array_push($lines, ...($paused ?: ['None.']));

        $subject = 'Daily summary: ' . $m['sends'] . ' sent' . ($open !== [] ? ', ' . count($open) . ' open problem' . (count($open) === 1 ? '' : 's') : ', all quiet');
        return ['subject' => $subject, 'body' => implode("\n", $lines) . "\n"];
    }

    /** @return list<string> the newest Gmail and Microsoft readings in plain words */
    private function reputation(): array
    {
        $out = [];
        if (empty($this->reputationOn['google'])) {
            $out[] = 'Gmail: not configured (needs the Google Postmaster Tools keys).';
        } else {
            $rows = $this->latestStats('google');
            if ($rows === []) $out[] = 'Gmail: no data yet.';
            foreach ($rows as $r) {
                $out[] = '- Gmail, ' . $r['domain'] . ' (' . $r['day'] . '): reputation ' . ($r['domain_reputation'] ?? 'not rated')
                    . ', spam reports ' . ($r['spam_rate'] === null ? 'no data' : round((float) $r['spam_rate'] * 100, 3) . ' percent');
            }
        }
        if (empty($this->reputationOn['snds'])) {
            $out[] = 'Microsoft: not configured (needs the SNDS key).';
        } else {
            $rows = $this->latestStats('snds');
            if ($rows === []) $out[] = 'Microsoft: no data yet.';
            foreach ($rows as $r) {
                $traps = (int) (json_decode($r['raw'], true)['trap hits'] ?? 0);
                $out[] = '- Microsoft, ' . $r['domain'] . ' (' . $r['day'] . '): filter ' . ($r['domain_reputation'] ?? 'unrated') . ', spam trap hits ' . $traps;
            }
        }
        return $out;
    }

    /** Each domain's newest day of figures from one provider. @return list<array<string,mixed>> */
    private function latestStats(string $source): array
    {
        return $this->db->all('SELECT domain, day, domain_reputation, spam_rate, raw FROM postmaster_stats p WHERE source = ?
            AND day = (SELECT MAX(day) FROM postmaster_stats WHERE source = ? AND domain = p.domain) ORDER BY domain', [$source, $source]);
    }
}
