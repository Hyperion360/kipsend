<?php $this->layout('layout'); ?>
<h1>Email Provider</h1>
<?php if (!$provider->isRelay()): ?>
<p class="ks-empty">Postfix-only mode. Nothing to set up.</p>
<?php else: ?>
<p class="ks-lede">Mail goes out through <?= $this->e($provider->label()) ?>. Each check below says what is working and, when it is not, what to do about it.</p>
<ul class="ks-checks">
  <?php foreach ($checks as $c): ?>
  <li>
    <span class="ks-badge ks-badge--<?= $c['ok'] ? 'ok' : 'bad' ?>"><?= $c['ok'] ? 'OK' : 'Fix this' ?></span>
    <strong><?= $this->e($c['title']) ?></strong>
    <p><?= $this->e($c['fix']) ?></p>
  </li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>
