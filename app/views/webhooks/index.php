<?php
use App\Dashboard\Fmt;
$this->layout('layout');
?>
<h1>Webhooks</h1>
<p class="ks-lede">A webhook tells your app what happened to its mail: delivered, bounced, complained about. We send a signed JSON request to your URL, and retry if it fails.</p>

<?php if ($hooks === []): ?>
<p class="ks-empty">No webhooks yet. Add one below, then use Send Test Event on its page to check that your app answers.</p>
<?php else: ?>
<div class="ks-tablewrap" tabindex="0" role="region" aria-label="Webhooks">
  <table>
    <caption class="ks-sr">Webhooks. Newest first.</caption>
    <thead><tr><th scope="col">URL</th><th scope="col"><span class="ks-sr">Actions</span></th><th scope="col">Events</th><th scope="col">Domain</th><th scope="col">Last delivery</th><th scope="col">State</th></tr></thead>
    <tbody>
      <?php foreach ($hooks as $h): ?>
      <tr<?= $h['active'] ? '' : ' class="ks-dim"' ?>>
        <th scope="row" class="ks-wrap"><a href="/webhooks/show/<?= (int) $h['id'] ?>"><?= $this->e($h['url']) ?></a></th>
        <td>
          <form method="post" action="/webhooks/<?= $h['active'] ? 'disable' : 'enable' ?>/<?= (int) $h['id'] ?>">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <button<?= $h['active'] ? ' class="ks-link-danger"' : '' ?> aria-label="Turn <?= $h['active'] ? 'off' : 'on' ?> <?= $this->e($h['url']) ?>"><?= $h['active'] ? 'Turn Off' : 'Turn On' ?></button>
          </form>
        </td>
        <td class="ks-wrap"><?= $this->e(implode(', ', $h['events'])) ?></td>
        <td><?= $h['domain'] === null ? '<span class="muted">Any domain</span>' : $this->e($h['domain']) ?></td>
        <td>
          <?php if ($h['last_state'] === null): ?><span class="muted">Nothing sent yet</span>
          <?php else: ?>
          <span class="ks-badge ks-badge--<?= Fmt::deliveryTone($h['last_state']) ?>"><?= $this->e($h['last_state'] === 'failed' ? 'Failed, retrying' : Fmt::label($h['last_state'])) ?></span>
          <?= $h['last_code'] !== null ? 'HTTP ' . (int) $h['last_code'] : '' ?> <small class="muted"><time><?= $this->e((string) $h['last_at']) ?></time></small>
          <?php endif; ?>
        </td>
        <td><span class="ks-badge ks-badge--<?= $h['active'] ? 'ok' : 'mute' ?>"><?= $h['active'] ? 'On' : 'Off' ?></span></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<section aria-labelledby="new-h" class="ks-panel">
  <h2 id="new-h">Add a Webhook</h2>
  <form method="post" action="/webhooks/create" class="ks-form">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <label>URL <small>(must start with https://)</small>
      <input type="url" name="url" required maxlength="500" placeholder="https://example.com/hooks/kipsend" autocapitalize="none" autocomplete="off" spellcheck="false"></label>
    <fieldset>
      <legend>Events to send</legend>
      <?php foreach ($allEvents as $ev): ?>
      <label><input type="checkbox" name="events[]" value="<?= $this->e($ev) ?>"<?= in_array($ev, ['message.delivered', 'message.bounced', 'message.complained'], true) ? ' checked' : '' ?>> <code><?= $this->e($ev) ?></code></label>
      <?php endforeach; ?>
    </fieldset>
    <label>Domain <small>(optional; leave on Any domain to hear about all of them)</small>
      <select name="domain_id">
        <option value="">Any domain</option>
        <?php foreach ($domains as $d): ?><option value="<?= (int) $d['id'] ?>"><?= $this->e($d['name']) ?></option><?php endforeach; ?>
      </select>
    </label>
    <button>Add Webhook</button>
  </form>
</section>
