<?php
use App\Dashboard\Fmt;
use App\Ops\Throttle;
$this->layout('layout');
$levelWords = [0 => 'Full speed', 1 => 'Slowed a little', 2 => 'Slowed a lot', 3 => 'Crawling, one delivery every five minutes'];
?>
<h1>Settings</h1>
<p class="ks-lede">How healthy sending is right now, in plain words. Everything here is read-only except Resume and Run All Checks.</p>

<section aria-labelledby="q-h" class="ks-panel">
  <h2 id="q-h">Mail Queue and Log</h2>
  <dl class="ks-facts">
    <div><dt>Messages waiting in the queue</dt>
      <dd><?php if ($queue === null): ?><span class="ks-badge ks-badge--mute">Unknown</span> <span class="muted">The queue could not be read from here.</span><?php else: ?><?= Fmt::num($queue) ?><?php endif; ?></dd></div>
    <div><dt>Log reader last ran</dt>
      <dd><?= $tailer['ran_at'] ? $this->e($tailer['ran_at']) . ' UTC <span class="muted">(' . $this->e($tailer['path']) . ')</span>' : '<span class="ks-badge ks-badge--warn">Never</span> <span class="muted">The log reader has not recorded a position yet.</span>' ?></dd></div>
    <div><dt>Newest delivery event</dt>
      <dd><?= $tailer['last_event_at'] ? $this->e(Fmt::label($tailer['last_event_kind'])) . ' for ' . $this->e($tailer['last_event_to']) . ' at ' . $this->e($tailer['last_event_at']) . ' UTC' : '<span class="muted">None yet.</span>' ?></dd></div>
    <div><dt>Delivery history kept for</dt><dd><?= (int) $retentionDays ?> days</dd></div>
    <div><dt>Unsubscribe links work for</dt><dd><?= (int) $linkDays ?> days</dd></div>
    <div><dt>Suppression list for the mail server</dt>
      <dd><?= $suppress_dirty ? 'Changed since the last hourly run; it is rewritten at the next one.' : 'Up to date.' ?><?= $postmap ? '' : ' <span class="muted">The hash file is not rebuilt automatically (postmap is not configured).</span>' ?></dd></div>
  </dl>
</section>

<section aria-labelledby="w-h" class="ks-panel">
  <h2 id="w-h">Warm-Up and Throttling</h2>
  <dl class="ks-facts">
    <div><dt>Daily cap while the server warms up</dt><dd><?= $warmup['cap'] === null ? 'Off' : Fmt::num($warmup['cap']) ?></dd></div>
    <div><dt>Used today</dt><dd><?= Fmt::num($warmup['used']) ?><?= $warmup['cap'] === null ? '' : ' of ' . Fmt::num($warmup['cap']) ?></dd></div>
  </dl>
  <h3>Speed per Mailbox Provider</h3>
  <ul>
    <?php foreach ($throttle as $group => $s): ?>
    <li><?= $this->e(ucfirst($group)) ?>: <?= $this->e($levelWords[$s['level']] ?? 'Level ' . $s['level']) ?>
      <span class="muted">(<?= $this->e(implode(', ', Throttle::GROUPS[$group])) ?>)</span></li>
    <?php endforeach; ?>
  </ul>
</section>

<section aria-labelledby="b-h" class="ks-panel">
  <h2 id="b-h">Sender Status</h2>
  <p class="muted">Sending stops on its own when bounces or complaints get too high. It stays stopped until you resume it here.</p>
  <div class="ks-tablewrap" tabindex="0" role="region" aria-labelledby="b-c">
    <table>
      <caption class="ks-sr" id="b-c">Domains and API keys with their pause state</caption>
      <thead><tr><th scope="col">Sender</th><th scope="col">State</th><th scope="col">Daily limit</th><th scope="col"><span class="ks-sr">Action</span></th></tr></thead>
      <tbody>
        <?php foreach ($domains as $d): ?>
        <tr>
          <th scope="row" class="ks-wrap">Domain <?= $this->e($d['name']) ?></th>
          <td><?= $d['paused_at'] ? '<span class="ks-badge ks-badge--bad">Paused</span> ' . $this->e($d['paused_reason'] ?? '') : '<span class="ks-badge ks-badge--ok">Sending</span>' ?></td>
          <td class="muted">No limit of its own; the key limits and the warm-up cap apply</td>
          <td><?php if ($d['paused_at']): ?>
            <form method="post" action="/settings/resume"><input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><input type="hidden" name="kind" value="domain"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>">
              <button aria-label="Resume domain <?= $this->e($d['name']) ?>">Resume</button></form><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
        <?php foreach ($keys as $k): ?>
        <tr>
          <th scope="row" class="ks-wrap">API key <?= $this->e($k['name']) ?> <code><?= $this->e($k['prefix']) ?></code></th>
          <td><?= $k['paused_at'] ? '<span class="ks-badge ks-badge--bad">Paused</span> ' . $this->e($k['paused_reason'] ?? '') : '<span class="ks-badge ks-badge--ok">Sending</span>' ?></td>
          <td><?= Fmt::num($k['daily_limit']) ?> a day<?= $k['domain'] ? ', only for ' . $this->e($k['domain']) : '' ?></td>
          <td><?php if ($k['paused_at']): ?>
            <form method="post" action="/settings/resume"><input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><input type="hidden" name="kind" value="key"><input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
              <button aria-label="Resume API key <?= $this->e($k['name']) ?>">Resume</button></form><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<section aria-labelledby="a-h" class="ks-panel">
  <h2 id="a-h">Open Alerts</h2>
  <?php if ($alerts === []): ?>
  <p class="ks-empty">Nothing needs attention.</p>
  <?php else: ?>
  <ul>
    <?php foreach ($alerts as $a): ?>
    <li><span class="ks-badge ks-badge--<?= $a['state'] === 'fail' ? 'bad' : 'warn' ?>"><?= $a['state'] === 'fail' ? 'Failing' : 'Warning' ?></span>
      <?= str_starts_with($a['key'], 'server:') ? '<strong>' . $this->e(Fmt::label(substr($a['key'], 7))) . '</strong>' : '<code>' . $this->e($a['key']) . '</code>' ?> since <?= $this->e($a['since']) ?> UTC<?= $a['detail'] !== '' ? '. ' . $this->e(strtok($a['detail'], "\n")) : '' ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section aria-labelledby="bl-h" class="ks-panel">
  <h2 id="bl-h">Blocklists</h2>
  <?php if ($blocklists === []): ?>
  <p class="ks-empty">Not checked yet. Press Run All Checks below.</p>
  <?php else: ?>
  <ul>
    <?php foreach ($blocklists as $b): ?>
    <?php $state = \App\Ops\Blocklists::state($b); ?>
    <li><span class="ks-badge ks-badge--<?= ['listed' => 'bad', 'unknown' => 'mute', 'clear' => 'ok'][$state] ?>"><?= ucfirst($state) ?></span>
      <code><?= $this->e($b['zone']) ?></code>, checked <?= $this->e($b['checked_at']) ?> UTC<?= $b['listed'] && $b['reason'] ? '. ' . $this->e($b['reason']) : '' ?><?= $b['error'] ? '. ' . $this->e($b['error']) : '' ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section aria-labelledby="p-h" class="ks-panel">
  <h2 id="p-h">Reputation Signals</h2>
  <?php if ($signals === []): ?>
  <p class="ks-empty">No Google Postmaster or Microsoft SNDS data in the last <?= (int) \App\Dashboard\SendingHealth::SIGNAL_DAYS ?> days. These switch on once their keys are set in the environment.</p>
  <?php else: ?>
  <div class="ks-tablewrap" tabindex="0" role="region" aria-labelledby="p-c">
    <table>
      <caption class="ks-sr" id="p-c">Latest reputation data from mailbox providers</caption>
      <thead><tr><th scope="col">Day (UTC)</th><th scope="col">Source</th><th scope="col">Domain or address</th><th scope="col">Spam rate</th><th scope="col">Reputation</th></tr></thead>
      <tbody>
        <?php foreach ($signals as $s): ?>
        <tr>
          <th scope="row"><time><?= $this->e($s['day']) ?></time></th>
          <td><?= $this->e($s['source'] === 'google' ? 'Google Postmaster' : ($s['source'] === 'snds' ? 'Microsoft SNDS' : $s['source'])) ?></td>
          <td class="ks-wrap"><?= $this->e($s['domain']) ?></td>
          <td><?= $s['spam_rate'] === null ? 'n/a' : $this->e(rtrim(rtrim(number_format((float) $s['spam_rate'] * 100, 2), '0'), '.')) . '%' ?></td>
          <td><?= $this->e(Fmt::label($s['domain_reputation'] ?? $s['ip_reputation'] ?? '') ?: 'n/a') ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<section aria-labelledby="s-h" class="ks-panel">
  <h2 id="s-h">Server DNS and Port 25</h2>
  <?php if ($server === []): ?>
  <p class="ks-empty">Not checked yet. Press Run All Checks below.</p>
  <?php else: ?>
  <ul>
    <?php foreach ($server as $c): [$word, $tone] = Fmt::check($c['status']); ?>
    <li><span class="ks-badge ks-badge--<?= $tone ?>"><?= $this->e($word) ?></span>
      <strong><?= $this->e(Fmt::label($c['check'])) ?></strong>: <?= $this->e($c['message']) ?>
      <span class="muted">(<?= $this->e($c['checked_at']) ?> UTC)</span></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <form method="post" action="/settings/checks" class="ks-inline">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <button>Run All Checks</button>
  </form>
  <p class="muted">Runs the server checks, the blocklist check and the DNS checks for your domains now. It can take up to a minute. Domains there is no time for are checked on the next scheduled run.</p>
</section>
