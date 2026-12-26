<?php
use App\Dashboard\Fmt;
$this->layout('layout');
?>
<h1>Messages</h1>
<form method="get" action="/messages" class="ks-filters" aria-label="Filter messages">
  <label>Status
    <select name="status">
      <option value="">Any status</option>
      <?php foreach ($statuses as $s): ?><option value="<?= $s ?>"<?= $f['status'] === $s ? ' selected' : '' ?>><?= Fmt::label($s) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>Recipient <small>(end with * for &ldquo;starts with&rdquo;)</small>
    <input type="text" name="recipient" value="<?= $this->e($f['recipient']) ?>" placeholder="ann@example.org or ann*" autocomplete="off">
  </label>
  <label>Sending domain
    <select name="domain">
      <option value="">Any domain</option>
      <?php foreach ($domains as $d): ?><option value="<?= $this->e($d) ?>"<?= $f['domain'] === $d ? ' selected' : '' ?>><?= $this->e($d) ?></option><?php endforeach; ?>
    </select>
  </label>
  <label>From date <input type="date" name="from" value="<?= $this->e($f['from']) ?>"></label>
  <label>Until date <input type="date" name="until" value="<?= $this->e($f['until']) ?>"></label>
  <div class="ks-actions">
    <button>Apply Filters</button>
    <?php if ($filtered): ?><a class="ks-standalone" href="/messages">Clear Filters</a><?php endif; ?>
  </div>
</form>

<?php if ($rows === []): ?>
<p class="ks-empty"><?= $filtered ? 'No messages match these filters. Try widening the dates or clearing a filter.' : ($page > 1 ? 'No more messages.' : 'No messages yet. Send one with the API.') ?></p>
<?php else: ?>
<div class="ks-tablewrap" tabindex="0" role="region" aria-label="Messages">
  <table>
    <caption class="ks-sr">Messages, newest first. Page <?= (int) $page ?>.</caption>
    <thead><tr><th scope="col">Status</th><th scope="col">Recipient</th><th scope="col">Subject</th><th scope="col">Domain</th><th scope="col">Content</th><th scope="col">Sent (UTC)</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $m): ?>
      <tr>
        <td><span class="ks-badge ks-badge--<?= Fmt::tone($m['d']) ?>"><?= Fmt::label($m['d']) ?></span></td>
        <td><a href="/messages/show/<?= $this->e($m['a']) ?>"><?= $this->e($m['b']) ?></a></td>
        <td class="ks-wrap"><?= $this->e($m['c']) ?></td>
        <td><?= $this->e($m['e']) ?></td>
        <td><span class="ks-badge ks-badge--<?= Fmt::ratingTone($m['i']) ?>"><?= $this->e(Fmt::scoreText($m['h'], $m['i'])) ?></span></td>
        <td><time datetime="<?= $this->e(str_replace(' ', 'T', $m['f'])) ?>Z"><?= $this->e($m['f']) ?></time></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<nav class="ks-pager" aria-label="Pages">
  <?php if ($newer): ?><a href="<?= $this->e($newer) ?>">Newer</a><?php else: ?><span aria-disabled="true">Newer</span><?php endif; ?>
  <span>Page <?= (int) $page ?></span>
  <?php if ($older): ?><a href="<?= $this->e($older) ?>">Older</a><?php else: ?><span aria-disabled="true">Older</span><?php endif; ?>
</nav>
<?php endif; ?>
