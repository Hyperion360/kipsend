<?php
// A button that asks before it acts. There is no JavaScript here (CSP), so the second click is a disclosure.
// $label names both clicks. $warning is HTML, so escape anything a person typed. $about tells screen readers
// which row this is, $fields are posted as hidden inputs, and $danger false drops the red frame.
?>
<details class="ks-details<?= ($danger ?? true) ? ' ks-details--danger' : '' ?>">
  <summary><?= $this->e($label) ?><?php if (isset($about)): ?><span class="ks-sr"> <?= $this->e($about) ?></span><?php endif; ?></summary>
  <p><?= $warning ?></p>
  <form method="post" action="<?= $this->e($action) ?>">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
<?php foreach ($fields ?? [] as $name => $value): ?>
    <input type="hidden" name="<?= $this->e($name) ?>" value="<?= $this->e($value) ?>">
<?php endforeach; ?>
    <button class="ks-link-danger">Yes, <?= $this->e($label) ?><?php if (isset($about)): ?><span class="ks-sr"> <?= $this->e($about) ?></span><?php endif; ?></button>
  </form>
</details>
