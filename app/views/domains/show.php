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
<p><span class="ks-badge ks-badge--<?= Fmt::tone($d['status']) ?>"><?= $this->e(Fmt::domainState($d['status'])) ?></span>
  <?php if ($d['paused_at']): ?><span class="ks-badge ks-badge--bad">Paused</span> <span class="muted"><?= $this->e($d['paused_reason'] ?? '') ?></span><?php endif; ?></p>
<p><a class="ks-standalone" href="/domains/dmarc/<?= $id ?>">DMARC reports</a></p>

<?php if (!$configured): ?>
<p class="ks-flash ks-flash--error" role="alert">The server address and name are not set, so the records that depend on them are hidden and checks cannot run. Set KIPSEND_SERVER_IP and KIPSEND_HELO_NAME in the environment.</p>
<?php endif; ?>

<section aria-labelledby="rec-h" class="ks-panel">
  <h2 id="rec-h">DNS Records to Publish</h2>
  <p class="muted">Add each record at your DNS host. Select a value to copy it.</p>
  <?php if (!in_array('dkim', array_column($records, 'check'), true)): // a relay signs with its own key and has its own row ?>
  <p>This domain has no DKIM key yet. <a href="#dk-h">Generate a key</a> first, and its record will be listed here.</p>
  <?php endif; ?>
  <?php foreach ($records as $r): $v = $verdict($r['check']); [$word, $tone] = Fmt::check($v['status'] ?? null); ?>
  <?= $this->render('domains/_record', ['r' => $r, 'badge' => $r['check'] !== '' ? [$word, $tone] : null, 'pieces' => $r['chunks']]) ?>
  <?php endforeach; ?>
</section>

<section aria-labelledby="chk-h" class="ks-panel">
  <h2 id="chk-h">Check Results</h2>
  <?php if ($checks === [] && $server === []): ?>
  <p class="ks-empty">Nothing has been checked yet. Press Check Now once the records are published.</p>
  <?php else: ?>
  <div class="ks-tablewrap" tabindex="0" role="region" aria-labelledby="chk-c">
    <table>
      <caption class="ks-sr" id="chk-c">Latest DNS check results for <?= $this->e($d['name']) ?></caption>
      <thead><tr><th scope="col">Check</th><th scope="col">Status</th><th scope="col">What was found</th><th scope="col">Checked (UTC)</th></tr></thead>
      <tbody>
        <?php foreach ($checks + $server as $name => $c): [$word, $tone] = Fmt::check($c['status']); ?>
        <tr>
          <th scope="row"><?= $this->e(Fmt::label($name)) ?></th>
          <td><span class="ks-badge ks-badge--<?= $tone ?>"><?= $this->e($word) ?></span></td>
          <td class="ks-wrap"><?= $this->e($c['message']) ?></td>
          <td><time><?= $this->e($c['checked_at']) ?></time></td>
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
  <?php if ($hasPending): ?><p class="muted">A new key is waiting. Publish its record above, then press Check Now<?= $hasActive ? ' and activate it.' : '. It starts signing when the domain passes.' ?></p><?php endif; ?>
</section>
