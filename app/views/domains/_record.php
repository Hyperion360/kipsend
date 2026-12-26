<?php // app/views/domains/_record.php: one DNS record to publish. $badge is [word, tone] or null; $pieces is the value split into DNS strings, or empty. ?>
<div class="ks-record">
  <h3><?= $this->e($r['title']) ?><?php if ($badge !== null): ?> <span class="ks-badge ks-badge--<?= $badge[1] ?>"><?= $this->e($badge[0]) ?></span><?php endif; ?></h3>
  <dl class="ks-facts">
    <div><dt>Type</dt><dd><?= $this->e($r['type']) ?></dd></div>
    <div class="ks-fact-wide"><dt>Name</dt><dd><code class="ks-keytext"><?= $this->e($r['host']) ?></code></dd></div>
    <div class="ks-fact-wide"><dt>Value</dt><dd><code class="ks-keytext"><?= $this->e($r['value']) ?></code></dd></div>
    <?php if ($pieces !== []): ?>
    <div class="ks-fact-wide"><dt>Value in pieces, for DNS hosts that cap each string at 255 characters</dt>
      <dd><code class="ks-keytext"><?= $this->e('"' . implode('" "', $pieces) . '"') ?></code></dd></div>
    <?php endif; ?>
  </dl>
  <p class="muted"><?= $this->e($r['note']) ?></p>
</div>
