<?php
use App\Dashboard\Fmt;
$this->layout('layout');
?>
<h1>Domains</h1>
<p class="ks-lede">A domain sends nothing until it is active. For now you switch it on by hand once its DNS is ready.</p>

<?php if ($domains === []): ?>
<p class="ks-empty">No domains yet. Add the first one below.</p>
<?php else: ?>
<div class="ks-tablewrap">
  <table>
    <caption class="ks-sr">Sending domains</caption>
    <thead><tr><th scope="col">Domain</th><th scope="col">Status</th><th scope="col">Bounce domain</th><th scope="col" class="ks-num">Sent, 30 days</th><th scope="col">Added (UTC)</th><th scope="col"><span class="ks-sr">Action</span></th></tr></thead>
    <tbody>
      <?php foreach ($domains as $d): ?>
      <tr>
        <th scope="row" class="ks-wrap"><?= $this->e($d['name']) ?></th>
        <td><span class="ks-badge ks-badge--<?= Fmt::tone($d['status']) ?>"><?= $this->e(Fmt::label($d['status'])) ?></span></td>
        <td><code><?= $this->e($d['bounce_domain']) ?></code></td>
        <td class="ks-num"><?= Fmt::num($d['sent30']) ?></td>
        <td><?= $this->e($d['created_at']) ?></td>
        <td>
          <form method="post" action="/domains/<?= $d['status'] === 'active' ? 'deactivate' : 'activate' ?>/<?= (int) $d['id'] ?>">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <button class="<?= $d['status'] === 'active' ? 'ks-link-danger' : '' ?>" aria-label="<?= $d['status'] === 'active' ? 'Deactivate' : 'Activate' ?> <?= $this->e($d['name']) ?>"><?= $d['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php /* DNS-CHECKS-PLACEHOLDER: the DNS check results get rendered here once that feature lands. Keep this section until then. */ ?>
<section aria-labelledby="dns-h" class="ks-panel ks-placeholder" data-slot="dns-checks">
  <h2 id="dns-h">DNS Checks</h2>
  <p class="muted">DNS checks appear here after the next update.</p>
</section>

<section aria-labelledby="add-h" class="ks-panel">
  <h2 id="add-h">Add a Domain</h2>
  <form method="post" action="/domains/add" class="ks-form">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <label>Domain name <input type="text" name="name" required placeholder="example.com" autocapitalize="none" autocomplete="off" spellcheck="false"></label>
    <label>Bounce domain <small>(optional; defaults to bounces. plus the domain name)</small>
      <input type="text" name="bounce_domain" placeholder="bounces.example.com" autocapitalize="none" autocomplete="off" spellcheck="false"></label>
    <button>Add Domain</button>
  </form>
</section>
