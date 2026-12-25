<?php
use App\Dashboard\Fmt;
$this->layout('layout');
$d = $domain;
$id = (int) $d['id'];
$hasPending = false;
$hasActive = false;
foreach ($keys as $k) {
    if ($k['status'] === 'pending') $hasPending = true;
    if ($k['status'] === 'active') $hasActive = true;
}
$verdict = fn (string $check) => $check === '' ? null : ($checks[$check] ?? $server[$check] ?? null);
?>
<p class="ks-crumb"><a href="/domains">Domains</a> / <span><?= $this->e($d['name']) ?></span></p>
<h1><?= $this->e($d['name']) ?></h1>
<p><span class="ks-badge ks-badge--<?= Fmt::tone($d['status']) ?>"><?= $this->e(Fmt::label($d['status'])) ?></span>
  <?php if ($d['paused_at']): ?><span class="ks-badge ks-badge--bad">Paused</span> <span class="muted"><?= $this->e($d['paused_reason'] ?? '') ?></span><?php endif; ?></p>
<p><a href="/domains/dmarc/<?= $id ?>">DMARC reports</a></p>

<?php if (!$configured): ?>
<p class="ks-flash ks-flash--error" role="alert">The server address and name are not set, so the records that depend on them are hidden and checks cannot run. Set KIPSEND_SERVER_IP and KIPSEND_HELO_NAME in the environment.</p>
<?php endif; ?>

<section aria-labelledby="rec-h" class="ks-panel">
  <h2 id="rec-h">DNS Records to Publish</h2>
  <p class="muted">Add each record at your DNS host. Select a value to copy it.</p>
  <?php foreach ($records as $r): $v = $verdict($r['check']); [$word, $tone] = Fmt::check($v['status'] ?? null); ?>
  <div class="ks-record">
    <h3><?= $this->e($r['title']) ?>
      <?php if ($r['check'] !== ''): ?><span class="ks-badge ks-badge--<?= $tone ?>"><?= $this->e($word) ?></span><?php endif; ?></h3>
    <dl class="ks-facts">
      <div><dt>Type</dt><dd><?= $this->e($r['type']) ?></dd></div>
      <div class="ks-fact-wide"><dt>Name</dt><dd><code class="ks-keytext"><?= $this->e($r['host']) ?></code></dd></div>
      <div class="ks-fact-wide"><dt>Value</dt><dd><code class="ks-keytext"><?= $this->e($r['value']) ?></code></dd></div>
      <?php if ($r['chunks'] !== []): ?>
      <div class="ks-fact-wide"><dt>Value in pieces, for DNS hosts that cap each string at 255 characters</dt>
        <dd><code class="ks-keytext"><?= $this->e('"' . implode('" "', $r['chunks']) . '"') ?></code></dd></div>
      <?php endif; ?>
    </dl>
    <p class="muted"><?= $this->e($r['note']) ?></p>
  </div>
  <?php endforeach; ?>
</section>

<section aria-labelledby="chk-h" class="ks-panel">
  <h2 id="chk-h">Check Results</h2>
  <?php if ($checks === [] && $server === []): ?>
  <p class="ks-empty">Nothing has been checked yet. Press Check Now once the records are published.</p>
  <?php else: ?>
  <div class="ks-tablewrap">
    <table>
      <caption class="ks-sr">Latest DNS check results for <?= $this->e($d['name']) ?></caption>
      <thead><tr><th scope="col">Check</th><th scope="col">Status</th><th scope="col">What was found</th><th scope="col">Checked (UTC)</th></tr></thead>
      <tbody>
        <?php foreach ($checks + $server as $name => $c): [$word, $tone] = Fmt::check($c['status']); ?>
        <tr>
          <th scope="row"><?= $this->e(Fmt::label($name)) ?></th>
          <td><span class="ks-badge ks-badge--<?= $tone ?>"><?= $this->e($word) ?></span></td>
          <td class="ks-wrap"><?= $this->e($c['message']) ?></td>
          <td><?= $this->e($c['checked_at']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <form method="post" action="/domains/check/<?= $id ?>" class="ks-inline">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <button>Check Now</button>
  </form>
</section>

<section aria-labelledby="dk-h" class="ks-panel">
  <h2 id="dk-h">DKIM Key Rotation</h2>
  <?php if ($keys === []): ?>
  <p class="ks-empty">No key yet. Generate one, publish its record, then activate it.</p>
  <?php else: ?>
  <ul>
    <?php foreach ($keys as $k): ?>
    <li><code><?= $this->e($k['selector']) ?></code>: <?= $this->e(Fmt::label($k['status'])) ?>, created <?= $this->e($k['created_at']) ?> UTC<?= $k['activated_at'] ? ', signing since ' . $this->e($k['activated_at']) . ' UTC' : '' ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <p class="muted">Rotate a key every year or so. A new key waits in DNS until its record passes the check; only then does it start signing. After the switch, keep the old record published for a few days so mail still in flight can be verified.</p>
  <div class="ks-inline">
    <form method="post" action="/domains/generatekey/<?= $id ?>">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <button<?= $hasPending ? ' disabled' : '' ?>>Generate New Key</button>
    </form>
    <form method="post" action="/domains/activatekey/<?= $id ?>">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <button<?= $hasPending ? '' : ' disabled' ?>>Activate New Key</button>
    </form>
  </div>
  <?php if ($hasPending): ?><p class="muted">A new key is waiting. Publish its record above, press Check Now, then activate it.</p><?php endif; ?>
</section>
