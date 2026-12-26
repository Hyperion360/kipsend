<?php $this->layout('layout'); ?>
<h1><?= empty($rotated) ? 'Your New Webhook' : 'New Signing Secret' ?></h1>
<?php if (!empty($rotated)): ?><p>Kipsend now signs with this new secret. Put it in your app now: until you do, your app still accepts the old one and rejects new requests. Failed deliveries are retried for about eight and a half hours.</p><?php endif; ?>
<div class="ks-secret" role="status">
  <p><strong>Copy this signing secret now.</strong> It is shown once. Your app uses it to check that a request really came from this server.</p>
  <p><code id="new-secret" class="ks-keytext"><?= $this->e($secret) ?></code></p>
  <p class="muted">Do not reload this page to look at it again.<?= empty($rotated) ? '' : ' Reloading makes another new secret.' ?> If you lose it, make a new secret from the webhook page.</p>
</div>
<dl class="ks-facts ks-panel">
  <div><dt>URL</dt><dd><?= $this->e($url) ?></dd></div>
  <div><dt>Events</dt><dd><?= $this->e(implode(', ', $events)) ?></dd></div>
  <div><dt>Domain</dt><dd><?= $domain === null ? 'Any domain' : $this->e($domain) ?></dd></div>
</dl>
<p><a class="ks-standalone" href="/webhooks/show/<?= (int) $id ?>">I have saved it, open this webhook to send a test event</a></p>
