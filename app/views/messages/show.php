<?php
use App\Dashboard\Fmt;
$this->layout('layout');
$m = $message;
?>
<p class="ks-crumb"><a href="/messages">Messages</a> / <span><?= $this->e($m['public_id']) ?></span></p>
<h1><?= $this->e($m['subject'] !== '' ? $m['subject'] : '(No Subject)') ?></h1>
<p><span class="ks-badge ks-badge--<?= Fmt::tone($m['status']) ?>"><?= Fmt::label($m['status']) ?></span>
  <?php if ($m['detail']): ?><span class="muted"><?= $this->e(Fmt::label($m['detail'])) ?></span><?php endif; ?></p>

<section aria-labelledby="sum-h" class="ks-panel">
  <h2 id="sum-h">Summary</h2>
  <dl class="ks-facts">
    <div><dt>From</dt><dd><?= $this->e($m['from_email']) ?></dd></div>
    <div><dt>To</dt><dd><a href="/messages?<?= $this->e(http_build_query(['recipient' => $m['to_email']])) ?>"><?= $this->e($m['to_email']) ?></a></dd></div>
    <div><dt>Domain</dt><dd><?= $this->e($m['domain']) ?></dd></div>
    <div><dt>API key</dt><dd><?= $m['key_name'] === null ? '<span class="muted">None</span>' : $this->e($m['key_name']) . ' <code>' . $this->e($m['key_prefix']) . '</code>' ?></dd></div>
    <div><dt>Message-ID</dt><dd><code><?= $this->e($m['message_id']) ?></code></dd></div>
    <div><dt>Content score</dt><dd><span class="ks-badge ks-badge--<?= Fmt::ratingTone($m['spam_rating']) ?>"><?= $this->e(Fmt::scoreText($m['spam_score'], $m['spam_rating'])) ?></span>
      <?php foreach (json_decode((string) $m['spam_categories'], true) ?: [] as $cat => $n): ?><small class="muted"><?= $this->e(Fmt::label((string) $cat)) ?>: <?= (int) $n ?></small> <?php endforeach; ?></dd></div>
    <div><dt>Size</dt><dd><?= Fmt::num($m['size']) ?> bytes</dd></div>
    <div><dt>Accepted</dt><dd><?= $this->e($m['created_at']) ?> UTC</dd></div>
    <div><dt>Last change</dt><dd><?= $this->e($m['updated_at']) ?> UTC</dd></div>
  </dl>
</section>

<section aria-labelledby="rt-h" class="ks-panel">
  <h2 id="rt-h">Retry</h2>
  <?php if ($retryBlocker === null): ?>
  <p>Hand the stored copy of this message back to the mail server for <?= $this->e($m['to_email']) ?>. Suppression, pauses and the warm-up cap are checked again first.</p>
  <form method="post" action="/messages/retry/<?= $this->e($m['public_id']) ?>" class="ks-inline">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <button>Retry Sending</button>
  </form>
  <?php else: ?>
  <p class="muted">Not retryable. <?= $this->e($retryBlocker) ?></p>
  <?php endif; ?>
</section>

<section aria-labelledby="ev-h" class="ks-panel">
  <h2 id="ev-h">Delivery Timeline</h2>
  <?php if ($events === [] && $m['status'] === 'suppressed'): ?>
  <p class="ks-empty">This message was not sent, because the address is on the suppression list.</p>
  <?php elseif ($events === []): ?>
  <p class="ks-empty">No delivery events yet. They appear once the mail server reports what happened.</p>
  <?php else: ?>
  <ol class="ks-timeline">
    <?php foreach ($events as $e): ?>
    <li>
      <p class="ks-event-head">
        <span class="ks-badge ks-badge--<?= Fmt::tone($e['kind'] === 'sent' ? 'delivered' : $e['kind']) ?>"><?= Fmt::label($e['kind'] === 'sent' ? 'delivered' : $e['kind']) ?></span>
        <?php if ($e['type'] === 'hard'): ?><span class="ks-badge ks-badge--bad">Hard failure</span>
        <?php elseif ($e['type'] === 'soft'): ?><span class="ks-badge ks-badge--warn">Soft failure</span><?php endif; ?>
        <?php if ($e['reputation']): ?><span class="ks-badge ks-badge--warn">Points at our reputation</span><?php endif; ?>
        <time datetime="<?= $this->e(str_replace(' ', 'T', $e['event_at'])) ?>Z"><?= $this->e($e['event_at']) ?> UTC</time>
      </p>
      <dl class="ks-facts">
        <?php if ($e['dsn']): ?><div><dt>DSN code</dt><dd><code><?= $this->e($e['dsn']) ?></code></dd></div><?php endif; ?>
        <?php if ($e['relay']): ?><div><dt>Relay</dt><dd><code><?= $this->e($e['relay']) ?></code></dd></div><?php endif; ?>
        <?php if ($e['queue_id']): ?><div><dt>Queue ID</dt><dd><code><?= $this->e($e['queue_id']) ?></code></dd></div><?php endif; ?>
        <?php if ($e['smtp_reply']): ?><div class="ks-fact-wide"><dt>Server reply</dt><dd><code class="ks-reply"><?= $this->e($e['smtp_reply']) ?></code></dd></div><?php endif; ?>
      </dl>
    </li>
    <?php endforeach; ?>
  </ol>
  <?php endif; ?>
</section>
