<?php
use App\Dashboard\Fmt;
$this->layout('layout');
?>
<h1>Domains</h1>
<p class="ks-lede">A domain sends nothing until it is active. Open a domain to see the DNS records to publish and the latest check results.</p>

<?php if ($domains === []): ?>
<p class="ks-empty">No domains yet. Add the first one below.</p>
<?php else: ?>
<div class="ks-tablewrap" tabindex="0" role="region" aria-label="Domains">
  <table>
    <caption class="ks-sr">Sending domains</caption>
    <thead><tr><th scope="col">Domain</th><th scope="col"><span class="ks-sr">Action</span></th><th scope="col">Status</th><th scope="col">DNS</th><th scope="col">Bounce domain</th><th scope="col" class="ks-num">Sent, 30 days</th><th scope="col">Added (UTC)</th></tr></thead>
    <tbody>
      <?php foreach ($domains as $d): ?>
      <tr>
        <th scope="row" class="ks-wrap"><a href="/domains/show/<?= (int) $d['id'] ?>"><?= $this->e($d['name']) ?></a></th>
        <td>
          <form method="post" action="/domains/<?= $d['status'] === 'active' ? 'deactivate' : 'activate' ?>/<?= (int) $d['id'] ?>">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <button class="<?= $d['status'] === 'active' ? 'ks-link-danger' : '' ?>" aria-label="<?= $d['status'] === 'active' ? 'Turn off' : 'Turn on' ?> <?= $this->e($d['name']) ?>"><?= $d['status'] === 'active' ? 'Turn Off' : 'Turn On' ?></button>
          </form>
        </td>
        <td><span class="ks-badge ks-badge--<?= Fmt::tone($d['status']) ?>"><?= $this->e(Fmt::domainState($d['status'])) ?></span></td>
        <?php [$dnsWord, $dnsTone] = Fmt::check($d['dns_status']); ?>
        <td><a href="/domains/show/<?= (int) $d['id'] ?>"><span class="ks-badge ks-badge--<?= $dnsTone ?>"><?= $this->e($dnsWord) ?></span><span class="ks-sr"> DNS checks for <?= $this->e($d['name']) ?></span></a></td>
        <td><code><?= $this->e($d['bounce_domain']) ?></code></td>
        <td class="ks-num"><?= Fmt::num($d['sent30']) ?></td>
        <td><time><?= $this->e($d['created_at']) ?></time></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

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
