<?php // Previous and next links for a paged table. $words names them; $page, when given, is shown between. ?>
<nav class="ks-pager" aria-label="Pages">
  <?php if ($newer): ?><a href="<?= $this->e($newer) ?>"><?= $this->e($words[0]) ?></a><?php else: ?><span aria-disabled="true"><?= $this->e($words[0]) ?></span><?php endif; ?>
<?php if (isset($page)): ?>
  <span>Page <?= (int) $page ?></span>
<?php endif; ?>
  <?php if ($older): ?><a href="<?= $this->e($older) ?>"><?= $this->e($words[1]) ?></a><?php else: ?><span aria-disabled="true"><?= $this->e($words[1]) ?></span><?php endif; ?>
</nav>
