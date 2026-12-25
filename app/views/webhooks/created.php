<?php $this->layout('layout'); ?>
<h1><?= empty($rotated) ? 'Your New Webhook' : 'New Signing Secret' ?></h1>
<?php if (!empty($rotated)): ?><p>The old secret stopped working just now. Update your app before the next delivery; failed deliveries are retried.</p><?php endif; ?>
<div class="ks-secret" role="status">
  <p><strong>Copy this signing secret now.</strong> It is shown once. Your app uses it to check that a request really came from this server.</p>
  <p><code id="new-secret" class="ks-keytext"><?= $this->e($secret) ?></code></p>
  <p class="muted">Do not reload this page to look at it again. If you lose it, make a new secret from the webhook page.</p>
</div>
<dl class="ks-facts ks-panel">
  <div><dt>URL</dt><dd><?= $this->e($url) ?></dd></div>
  <div><dt>Events</dt><dd><?= $this->e(implode(', ', $events)) ?></dd></div>
  <div><dt>Domain</dt><dd><?= $domain === null ? 'Any domain' : $this->e($domain) ?></dd></div>
</dl>
<p><a href="/webhooks/show/<?= (int) $id ?>">I have saved it, open this webhook to send a test event</a></p>
