<?php
use App\Dashboard\Fmt;
$this->layout('layout');
$h = $hook;
?>
<p class="ks-crumb"><a href="/webhooks">Webhooks</a> / <span>Webhook</span></p>
<h1>Webhook</h1>
<p class="ks-lede"><code><?= $this->e($h['url']) ?></code></p>

<dl class="ks-facts ks-panel">
  <div><dt>State</dt><dd><span class="ks-badge ks-badge--<?= $h['active'] ? 'ok' : 'mute' ?>"><?= $h['active'] ? 'On' : 'Off' ?></span></dd></div>
  <div><dt>Events</dt><dd><?= $this->e(implode(', ', $h['events'])) ?></dd></div>
  <div><dt>Domain</dt><dd><?= $h['domain'] === null ? 'Any domain' : $this->e($h['domain']) ?></dd></div>
  <div><dt>Added (UTC)</dt><dd><?= $this->e($h['created_at']) ?></dd></div>
</dl>

<section class="ks-panel" aria-labelledby="act-h">
  <h2 id="act-h">Actions</h2>
  <div class="ks-inline">
    <form method="post" action="/webhooks/test/<?= (int) $h['id'] ?>">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <button>Send Test Event</button>
    </form>
    <form method="post" action="/webhooks/<?= $h['active'] ? 'disable' : 'enable' ?>/<?= (int) $h['id'] ?>">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <button<?= $h['active'] ? ' class="ks-link-danger"' : '' ?>><?= $h['active'] ? 'Turn Off' : 'Turn On' ?></button>
    </form>
  </div>
  <?php // No JavaScript here (CSP), so the second click is a disclosure. ?>
  <details class="ks-details">
    <summary>Make New Secret</summary>
    <p>Kipsend signs with the new secret at once, and your app rejects requests until you give it that secret.</p>
    <form method="post" action="/webhooks/rotate/<?= (int) $h['id'] ?>">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <button class="ks-link-danger">Yes, Make New Secret</button>
    </form>
  </details>
  <details class="ks-details ks-details--danger">
    <summary>Delete Webhook</summary>
    <p>Nothing more is sent to this address, and its delivery history is removed. This cannot be undone.</p>
    <form method="post" action="/webhooks/delete/<?= (int) $h['id'] ?>">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <button class="ks-link-danger">Yes, Delete Webhook</button>
    </form>
  </details>
</section>

<section aria-labelledby="hist-h">
  <h2 id="hist-h">Recent Deliveries</h2>
  <?php if ($deliveries === []): ?>
  <p class="ks-empty">Nothing has been sent to this webhook yet. Send a test event to try it.</p>
  <?php else: ?>
  <div class="ks-tablewrap" tabindex="0" role="region" aria-labelledby="hist-c">
    <table>
      <caption class="ks-sr" id="hist-c">The last <?= count($deliveries) ?> delivery attempts, newest first.</caption>
      <thead><tr><th scope="col">Event</th><th scope="col">Result</th><th scope="col">HTTP</th><th scope="col" class="ks-num">Time</th><th scope="col">What the endpoint said</th><th scope="col">Tried (UTC)</th><th scope="col"><span class="ks-sr">Redeliver</span></th></tr></thead>
      <tbody>
        <?php foreach ($deliveries as $d):
          $label = match ($d['state']) { 'failed' => 'Failed, retried', 'pending' => 'Waiting', default => Fmt::label($d['state']) }; ?>
        <tr>
          <th scope="row" class="ks-wrap"><code><?= $this->e($d['d_event']) ?></code><br><small class="muted">attempt <?= (int) $d['attempt'] ?></small></th>
          <td><span class="ks-badge ks-badge--<?= Fmt::deliveryTone($d['state']) ?>"><?= $this->e($label) ?></span><?php if ($d['state'] === 'pending'): ?><br><small class="muted">due <time><?= $this->e($d['next_attempt_at']) ?></time></small><?php endif; ?></td>
          <td><?= $d['status_code'] === null ? '<span class="muted">None</span>' : (int) $d['status_code'] ?></td>
          <td class="ks-num"><?= $d['duration_ms'] === null ? '' : Fmt::num($d['duration_ms']) . ' ms' ?></td>
          <td class="ks-wrap"><?= $this->e((string) ($d['error'] ?? '')) ?><?= $d['error'] !== null && $d['response_excerpt'] !== null ? '<br>' : '' ?><?= $d['response_excerpt'] === null ? '' : '<small class="muted">' . $this->e($d['response_excerpt']) . '</small>' ?></td>
          <td><?= $d['attempted_at'] === null ? '<span class="muted">Not yet</span>' : '<time>' . $this->e($d['attempted_at']) . '</time>' ?></td>
          <td>
            <form method="post" action="/webhooks/redeliver/<?= (int) $d['d_id'] ?>">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <button aria-label="Redeliver <?= $this->e($d['d_event']) ?> from attempt <?= (int) $d['attempt'] ?>">Redeliver</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
