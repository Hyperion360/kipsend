<?php
use App\Dashboard\{Fmt, Overview};
use App\Mail\ApiKeys;
$this->layout('layout');
?>
<h1>API Keys</h1>
<p class="ks-lede">Apps send mail with a key. Make one key per app, so you can revoke one without touching the others.</p>

<?php if ($keys === []): ?>
<p class="ks-empty">No API keys yet. Create one below, then send mail with it.</p>
<?php else: ?>
<div class="ks-tablewrap" tabindex="0" role="region" aria-label="API keys">
  <table class="ks-keys">
    <caption class="ks-sr">API keys. Active keys first.</caption>
    <thead><tr><th scope="col">Name</th><th scope="col"><span class="ks-sr">Revoke</span></th><th scope="col">Key starts with</th><th scope="col">Domain</th><th scope="col" class="ks-num">Used today</th><th scope="col">Daily limit</th><th scope="col">Content policy</th><th scope="col">Last used (UTC)</th><th scope="col">State</th></tr></thead>
    <tbody>
      <?php foreach ($keys as $k):
        $revoked = $k['revoked_at'] !== null;
        $near = !$revoked && $k['lim'] > 0 && $k['used'] >= $k['lim'] * Overview::NEAR_LIMIT; ?>
      <tr<?= $revoked ? ' class="ks-dim"' : '' ?>>
        <th scope="row" class="ks-wrap"><?= $this->e($k['n']) ?></th>
        <td>
          <?php if (!$revoked): // No JavaScript here (CSP), so the second click is a disclosure. ?>
          <details class="ks-details ks-details--danger">
            <summary>Revoke<span class="ks-sr"> <?= $this->e($k['n']) ?></span></summary>
            <p>The app using <strong><?= $this->e($k['n']) ?></strong> stops sending at once. This cannot be undone.</p>
            <form method="post" action="/keys/revoke/<?= (int) $k['id'] ?>">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <button class="ks-link-danger">Yes, Revoke<span class="ks-sr"> <?= $this->e($k['n']) ?></span></button>
            </form>
          </details>
          <?php endif; ?>
        </td>
        <td><code><?= $this->e($k['prefix']) ?></code></td>
        <td><?= $k['domain'] === null ? '<span class="muted">Any domain</span>' : $this->e($k['domain']) ?></td>
        <td class="ks-num"><?= Fmt::num($k['used']) ?><?php if ($near): ?> <span class="ks-badge ks-badge--warn"><?= Fmt::limitLabel($k['used'], $k['lim']) ?></span><?php endif; ?></td>
        <td>
          <?php if ($revoked): ?><?= Fmt::num($k['lim']) ?>
          <?php else: ?>
          <form method="post" action="/keys/limit/<?= (int) $k['id'] ?>" class="ks-inline">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <label><span class="ks-sr">Daily limit for <?= $this->e($k['n']) ?></span>
              <input type="number" name="daily_limit" value="<?= (int) $k['lim'] ?>" min="1" max="1000000" required class="ks-narrow"></label>
            <button>Save</button>
          </form>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($revoked): ?><?= $this->e(Fmt::label($k['spam_policy'])) ?>
          <?php else: ?>
          <form method="post" action="/keys/spam/<?= (int) $k['id'] ?>" class="ks-inline">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <label><span class="ks-sr">Content policy for <?= $this->e($k['n']) ?></span>
              <select name="spam_policy">
                <?php foreach (ApiKeys::POLICIES as $v => $l): ?><option value="<?= $v ?>"<?= $k['spam_policy'] === $v ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
              </select></label>
            <label><span class="ks-sr">Minimum content score for <?= $this->e($k['n']) ?></span>
              <input type="number" name="spam_min_score" value="<?= (int) $k['spam_min'] ?>" min="0" max="100" required class="ks-narrow"></label>
            <button>Save</button>
          </form>
          <?php endif; ?>
        </td>
        <td><?= $k['last_used_at'] === null ? '<span class="muted">Never</span>' : '<time>' . $this->e($k['last_used_at']) . '</time>' ?></td>
        <td><?php if ($revoked): ?><span class="ks-badge ks-badge--bad">Revoked</span> <small class="muted"><time><?= $this->e($k['revoked_at']) ?></time></small><?php else: ?><span class="ks-badge ks-badge--ok">Active</span><?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<section aria-labelledby="new-h" class="ks-panel">
  <h2 id="new-h">Create a Key</h2>
  <form method="post" action="/keys/create" class="ks-form">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <label>Name <small>(for example, the app that will use it)</small> <input type="text" name="name" required maxlength="100"></label>
    <label>Sending domain
      <select name="domain_id">
        <option value="">Any domain</option>
        <?php foreach ($domains as $d): ?><option value="<?= (int) $d['id'] ?>"><?= $this->e($d['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <label>Daily limit <small>(messages per UTC day; start low and raise it later)</small>
      <input type="number" name="daily_limit" value="<?= (int) $defaultLimit ?>" min="1" max="1000000" required></label>
    <label>Content policy <small>(needs a content scorer; Off never acts, Warn reports the score, Block refuses wording under the minimum)</small>
      <select name="spam_policy">
        <?php foreach (ApiKeys::POLICIES as $v => $l): ?><option value="<?= $v ?>"<?= $v === 'off' ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
      </select></label>
    <label>Minimum content score <small>(0 to 100, used by Block)</small>
      <input type="number" name="spam_min_score" value="<?= ApiKeys::DEFAULT_MIN_SCORE ?>" min="0" max="100" required></label>
    <button>Create Key</button>
  </form>
</section>
