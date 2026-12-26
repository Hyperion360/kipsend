<?php $this->layout('layout'); ?>
<h1>Your New API Key</h1>
<div class="ks-secret" role="status">
  <p><strong>Copy this key now.</strong> It is shown once. We keep only a fingerprint, so nobody can show it to you again.</p>
  <p><code id="new-key" class="ks-keytext"><?= $this->e($plain) ?></code></p>
  <p class="muted">Send it as <code>Authorization: Bearer <?= $this->e(substr($plain, 0, 9)) ?>&hellip;</code> on every request. Do not reload this page to look at it again.</p>
</div>
<dl class="ks-facts ks-panel">
  <div><dt>Name</dt><dd><?= $this->e($name) ?></dd></div>
  <div><dt>Domain</dt><dd><?= $domain === null ? 'Any domain' : $this->e($domain) ?></dd></div>
  <div><dt>Daily limit</dt><dd><?= number_format($limit) ?> messages</dd></div>
  <div><dt>Content policy</dt><dd><?= $this->e(App\Dashboard\Fmt::label($policy)) ?><?= $policy === 'block' ? ', minimum score ' . (int) $minScore : '' ?></dd></div>
</dl>
<p><a class="ks-standalone" href="/keys">I have saved it, back to API keys</a></p>
