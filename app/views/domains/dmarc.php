<?php
use App\Dashboard\Fmt;
$this->layout('layout');
$d = $domain;
?>
<p class="ks-crumb"><a href="/domains">Domains</a> / <a href="/domains/show/<?= (int) $d['id'] ?>"><?= $this->e($d['name']) ?></a> / <span>DMARC reports</span></p>
<h1>DMARC Reports for <?= $this->e($d['name']) ?></h1>
<p class="muted">Receiving providers send these reports about mail that claimed to be from this domain. They are not verified, since anyone can send one, and they change nothing on their own. The totals cover the last 90 days.</p>
<?php if ($sources !== [] || $after !== '' || $relay): // otherwise the record note below says this ?>
<p class="muted">If a parent domain already enforces <code>p=quarantine</code> or <code>p=reject</code>, keep that policy in this domain's <code>_dmarc</code> record rather than <code>p=none</code>.</p>
<?php endif; ?>

<section aria-labelledby="src-h" class="ks-panel">
  <h2 id="src-h">Sending Addresses</h2>
  <?php if ($sources !== []): ?>
  <div class="ks-tablewrap">
    <table>
      <caption class="ks-sr">Messages per sending address for <?= $this->e($d['name']) ?></caption>
      <thead><tr><th scope="col">Source address</th><th scope="col">Messages</th><th scope="col">Passed DKIM</th><th scope="col">Passed SPF</th></tr></thead>
      <tbody>
        <?php foreach ($sources as $s): ?>
        <tr>
          <th scope="row"><?= $this->e($s['source_ip']) ?></th>
          <td><?= $this->e(Fmt::num($s['total'])) ?></td>
          <td><?= $this->e(Fmt::num($s['dkim_pass'])) ?></td>
          <td><?= $this->e(Fmt::num($s['spf_pass'])) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($next !== null): ?>
  <nav class="ks-pager" aria-label="Pages"><a href="<?= $this->e('/domains/dmarc/' . (int) $d['id'] . '?after=' . urlencode($next)) ?>">Next page</a></nav>
  <?php endif; ?>
  <?php elseif ($after !== ''): ?>
  <p class="ks-empty">No more sources.</p>
  <?php elseif ($relay): ?>
  <p class="ks-empty">Reports are not collected on this server when mail goes through Amazon SES or Azure Communication Services.</p>
  <?php else: ?>
  <p class="ks-empty">No reports yet. They usually arrive within a day or two of publishing the record, and only if this domain has its own <code>_dmarc</code> record naming the dmarc@ address:</p>
  <?php foreach ($records as $r): ?>
  <div class="ks-record">
    <h3><?= $this->e($r['title']) ?></h3>
    <dl class="ks-facts">
      <div><dt>Type</dt><dd><?= $this->e($r['type']) ?></dd></div>
      <div class="ks-fact-wide"><dt>Name</dt><dd><code class="ks-keytext"><?= $this->e($r['host']) ?></code></dd></div>
      <div class="ks-fact-wide"><dt>Value</dt><dd><code class="ks-keytext"><?= $this->e($r['value']) ?></code></dd></div>
    </dl>
    <p class="muted"><?= $this->e($r['note']) ?></p>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</section>
