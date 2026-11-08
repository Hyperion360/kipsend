<?php // app/src/Ops/CircuitBreaker.php
namespace App\Ops;
use App\Support\Tx;
use App\Webhooks\Emitter;
use Kip\Database;

/**
 * Pauses a domain or an API key whose mail is bouncing or being reported as
 * spam, before the shared IP pays for it. Rates are measured over the larger
 * of the last N sent messages or the last H hours, and nothing trips below a
 * minimum sample, so three bounces out of five sends never pause anyone.
 * A pause is lifted only by an operator (resume), never by time.
 */
final class CircuitBreaker
{
    public const DEFAULTS = [
        'min_sends' => 50,
        'pause_bounce_rate' => 0.05,
        'pause_complaint_rate' => 0.001,
        'warn_factor' => 0.5,
        'window_messages' => 500,
        'window_hours' => 24,
    ];

    /** @var array<string, int|float> */
    private array $cfg;
    /** @var \Closure(): int */
    private \Closure $clock;
    private Settings $settings;
    private Emitter $events;

    /** @param array<string, int|float> $config overrides for DEFAULTS */
    public function __construct(private Database $db, private Alerts $alerts, array $config = [], ?callable $clock = null, ?Emitter $events = null)
    {
        $this->events = $events ?? new Emitter($db);
        $this->cfg = $config + self::DEFAULTS;
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : time(...);
        $this->settings = new Settings($db);
    }

    /** @return list<array{kind:string,name:string,state:string,detail:string}> */
    public function evaluate(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT id, name, paused_at FROM domains ORDER BY id') as $d) {
            $out[] = $this->check('domain', (int) $d['id'], $d['name'], 'domain_id', $d['paused_at'] !== null, "Domain {$d['name']}", 'domains');
        }
        foreach ($this->db->all('SELECT id, name, paused_at FROM api_keys WHERE revoked_at IS NULL ORDER BY id') as $k) {
            $out[] = $this->check('key', (int) $k['id'], $k['name'], 'api_key_id', $k['paused_at'] !== null, "API key {$k['name']}", 'api_keys');
        }
        return $out;
    }

    /** @return array{kind:string,name:string,state:string,detail:string} */
    private function check(string $kind, int $id, string $name, string $column, bool $paused, string $title, string $table): array
    {
        $alertKey = "breaker:$kind:" . ($kind === 'key' ? $id : $name);
        if ($paused) {
            $reason = (string) $this->db->one("SELECT paused_reason FROM $table WHERE id = ?", [$id])['paused_reason'];
            $detail = "$title is paused. $reason\nSending stays off until you run: kipsend resume $kind $name";
            $this->alerts->report($alertKey, Alerts::FAIL, "$title is paused", $detail);
            return ['kind' => $kind, 'name' => $name, 'state' => 'paused', 'detail' => $reason];
        }

        $now = ($this->clock)();
        $from = RateWindow::windowStart($this->db, $column, $id, (int) $this->cfg['window_messages'], (int) $this->cfg['window_hours'], $now);
        $resumed = $this->settings->get("breaker_resumed:$kind:$id");
        // After a resume, judge only mail sent since, so old bounces do not re-trip it at once.
        if ($resumed !== null && ($from === null || $resumed > $from)) $from = $resumed;
        $m = RateWindow::measure($this->db, $column, $id, $from);

        $bounce = $m['sends'] > 0 ? $m['bounces'] / $m['sends'] : 0.0;
        $complaint = $m['sends'] > 0 ? $m['complaints'] / $m['sends'] : 0.0;
        $summary = sprintf('%d of %d recent messages bounced (%s) and %d were reported as spam (%s).',
            $m['bounces'], $m['sends'], self::pct($bounce), $m['complaints'], self::pct($complaint));

        $state = 'ok';
        $detail = $summary;
        if ($m['sends'] >= (int) $this->cfg['min_sends']) {
            $pauseB = (float) $this->cfg['pause_bounce_rate'];
            $pauseC = (float) $this->cfg['pause_complaint_rate'];
            $warnF = (float) $this->cfg['warn_factor'];
            if ($bounce > $pauseB || $complaint > $pauseC) {
                $why = $bounce > $pauseB
                    ? sprintf('Bounce rate %s is over the %s limit.', self::pct($bounce), self::pct($pauseB))
                    : sprintf('Spam complaint rate %s is over the %s limit.', self::pct($complaint), self::pct($pauseC));
                $reason = "$why $summary";
                // The event is written in the same transaction as the pause, and only when this run changed the row.
                Tx::run($this->db, function () use ($table, $id, $reason, $now) {
                    $changed = $this->db->query("UPDATE $table SET paused_at = ?, paused_reason = ? WHERE id = ? AND paused_at IS NULL", [gmdate('Y-m-d H:i:s', $now), $reason, $id])->rowCount();
                    if ($changed === 1 && $table === 'domains') $this->events->emit('domain.paused', $id, null, ['reason' => $reason]);
                });
                $this->alerts->report($alertKey, Alerts::FAIL, "$title was paused automatically",
                    "$reason\nNothing more will be sent for it until you check why and run: kipsend resume $kind $name");
                return ['kind' => $kind, 'name' => $name, 'state' => 'paused', 'detail' => $reason];
            }
            if ($bounce > $pauseB * $warnF || $complaint > $pauseC * $warnF) {
                $state = 'warn';
                $detail = "$title is getting close to the pause limits (" . self::pct($pauseB) . ' bounces, ' . self::pct($pauseC) . " spam reports). $summary";
                $this->alerts->report($alertKey, Alerts::WARN, "$title is close to being paused", $detail);
                return ['kind' => $kind, 'name' => $name, 'state' => $state, 'detail' => $detail];
            }
        } else {
            $detail = "Not enough sends to judge yet ({$m['sends']} of {$this->cfg['min_sends']} needed).";
        }
        $this->alerts->report($alertKey, Alerts::OK, $title, 'Bounce and spam report rates are back in range.');
        return ['kind' => $kind, 'name' => $name, 'state' => $state, 'detail' => $detail];
    }

    /**
     * Lifts a pause by name. Returns how many rows were resumed. Live key names are unique (case aside), so a key name picks one key.
     */
    public function resume(string $kind, string $name): int
    {
        [$table, $col] = match ($kind) {
            'domain' => ['domains', 'name'],
            'key' => ['api_keys', 'name'],
            default => throw new \InvalidArgumentException("resume what? Use 'domain' or 'key'."),
        };
        // A revoked key keeps its name, so it must not shadow the live key that reuses it.
        $live = $kind === 'key' ? ' AND revoked_at IS NULL' : '';
        $nocase = $kind === 'key' ? ' COLLATE NOCASE' : '';
        $rows = $this->db->all("SELECT id, name FROM $table WHERE $col = ?$nocase AND paused_at IS NOT NULL$live", [$kind === 'domain' ? strtolower($name) : $name]);
        foreach ($rows as $r) {
            $this->db->query("UPDATE $table SET paused_at = NULL, paused_reason = NULL WHERE id = ?", [$r['id']]);
            $this->settings->set("breaker_resumed:$kind:{$r['id']}", gmdate('Y-m-d H:i:s', ($this->clock)()), ($this->clock)());
            $title = ($kind === 'domain' ? 'Domain ' : 'API key ') . $r['name'];
            $this->alerts->report('breaker:' . $kind . ':' . ($kind === 'key' ? $r['id'] : $r['name']), Alerts::OK, "$title is sending again", "$title was resumed by an operator.");
        }
        return count($rows);
    }

    private static function pct(float $rate): string
    {
        return rtrim(rtrim(number_format($rate * 100, 2), '0'), '.') . ' percent';
    }
}
