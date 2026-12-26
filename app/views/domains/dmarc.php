<?php
use App\Dashboard\Fmt;
$this->layout('layout');
$d = $domain;
?>
<p class="ks-crumb"><a href="/domains">Domains</a> / <a href="/domains/show/<?= (int) $d['id'] ?>"><?= $this->e($d['name']) ?></a> / <span>DMARC reports</span></p>
<h1>DMARC Reports for <?= $this->e($d['name']) ?></h1>
<p class="ks-lede">Receiving providers send these reports about mail that claimed to be from this domain. They are not verified, since anyone can send one, and they change nothing on their own. The totals cover the last 90 days.</p>
<?php if ($sources !== [] || $after !== '' || $relay): // otherwise the record note below says this ?>
<p class="ks-lede">If a parent domain already enforces <code>p=quarantine</code> or <code>p=reject</code>, keep that policy in this domain's <code>_dmarc</code> record rather than <code>p=none</code>.</p>
<?php endif; ?>

<section aria-labelledby="src-h" class="ks-panel">
  <h2 id="src-h">Sending Addresses</h2>
  <?php if ($sources !== []): ?>
  <div class="ks-tablewrap" tabindex="0" role="region" aria-labelledby="src-c">
    <table>
      <caption class="ks-sr" id="src-c">Messages per sending address for <?= $this->e($d['name']) ?></caption>
      <thead><tr><th scope="col">Source address</th><th scope="col" class="ks-num">Messages</th><th scope="col" class="ks-num">Passed DKIM</th><th scope="col" class="ks-num">Passed SPF</th></tr></thead>
      <tbody>
        <?php foreach ($sources as $s): ?>
        <tr>
          <th scope="row"><?= $this->e($s['source_ip']) ?></th>
          <td class="ks-num"><?= $this->e(Fmt::num($s['total'])) ?></td>
          <td class="ks-num"><?= $this->e(Fmt::num($s['dkim_pass'])) ?></td>
          <td class="ks-num"><?= $this->e(Fmt::num($s['spf_pass'])) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php elseif ($after !== ''): ?>
  <p class="ks-empty">No more sources.</p>
  <?php elseif ($relay): ?>
  <p class="ks-empty">Reports are not collected on this server when mail goes through Amazon SES or Azure Communication Services.</p>
  <?php else: ?>
  <p class="ks-empty">No reports yet. They usually arrive within a day or two of publishing the record, and only if this domain has its own <code>_dmarc</code> record naming the dmarc@ address:</p>
  <?php foreach ($records as $r): ?>
  <?= $this->render('domains/_record', ['r' => $r, 'badge' => null, 'pieces' => []]) ?>
  <?php endforeach; ?>
  <?php endif; ?>
  <?php if ($after !== '' || $next !== null): ?>
  <nav class="ks-pager" aria-label="Pages">
    <?php if ($after !== ''): ?><a href="/domains/dmarc/<?= (int) $d['id'] ?>">First page</a><?php endif; ?>
    <?php if ($next !== null): ?><a href="<?= $this->e('/domains/dmarc/' . (int) $d['id'] . '?after=' . urlencode($next)) ?>">Next page</a><?php endif; ?>
  </nav>
  <?php endif; ?>
</section>
