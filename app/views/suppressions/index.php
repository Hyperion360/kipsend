<?php
use App\Dashboard\Fmt;
$this->layout('layout');
?>
<h1>Suppressions</h1>
<p class="ks-lede">Addresses this server will not send to. Bounces and complaints add them automatically.</p>

<form method="get" action="/suppressions" class="ks-filters" role="search" aria-label="Search suppressions">
  <label>Address starts with <input type="search" name="q" value="<?= $this->e($q) ?>" autocomplete="off" placeholder="ann@"></label>
  <div class="ks-actions">
    <button>Search</button>
    <?php if ($q !== ''): ?><a class="ks-standalone" href="/suppressions">Clear Search</a><?php endif; ?>
    <a class="ks-standalone" href="/suppressions/export" download>Download CSV</a>
  </div>
</form>

<?php if ($rows === [] && $newer): ?>
<p class="ks-empty">No more suppressions. <a href="<?= $this->e('/suppressions' . ($q === '' ? '' : '?' . http_build_query(['q' => $q]))) ?>">Back to the first page</a></p>
<?php elseif ($rows === []): ?>
<p class="ks-empty"><?= $q !== '' ? 'No suppressed address starts with that. Try fewer letters.' : 'No suppressions yet. Hard bounces and complaints will be added here, or add one below.' ?></p>
<?php else: ?>
<div class="ks-tablewrap" tabindex="0" role="region" aria-label="Suppressions">
  <table>
    <caption class="ks-sr">Suppressed addresses, alphabetical</caption>
    <thead><tr><th scope="col">Address</th><th scope="col"><span class="ks-sr">Remove</span></th><th scope="col">Reason</th><th scope="col">Source</th><th scope="col">DSN</th><th scope="col">Added (UTC)</th><th scope="col">Expires</th></tr></thead>
    <tbody>
      <?php foreach ($rows as $r):
        $lapsed = $r['expires_at'] !== null && $r['expires_at'] <= $now; ?>
      <tr>
        <th scope="row" class="ks-wrap"><?= $this->e($r['email']) ?>
          <?php if ($r['detail']): ?><br><small class="muted"><?= $this->e($r['detail']) ?></small><?php endif; ?></th>
        <td><?php // Next to the address so the question stays on screen. No JavaScript here (CSP), so the second click is a disclosure. ?>
          <details class="ks-details ks-details--danger">
            <summary>Remove<span class="ks-sr"> <?= $this->e($r['email']) ?></span></summary>
            <p>Mail to this address will be sent again.</p>
            <form method="post" action="/suppressions/remove">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <input type="hidden" name="email" value="<?= $this->e($r['email']) ?>">
              <button class="ks-link-danger">Yes, Remove<span class="ks-sr"> <?= $this->e($r['email']) ?></span></button>
            </form>
          </details>
        </td>
        <td><span class="ks-badge ks-badge--<?= $r['reason'] === 'complaint' ? 'bad' : 'mute' ?>"><?= $this->e(Fmt::label($r['reason'])) ?></span></td>
        <td><?= $this->e($r['source']) ?></td>
        <td><?= $r['dsn'] ? '<code>' . $this->e($r['dsn']) . '</code>' : '<span class="muted">None</span>' ?></td>
        <td><?= $this->e($r['created_at']) ?></td>
        <td><?php if ($r['expires_at'] === null): ?>Never<?php elseif ($lapsed): ?><span class="ks-badge ks-badge--mute">Lapsed</span> <?= $this->e($r['expires_at']) ?><?php else: ?><?= $this->e($r['expires_at']) ?><?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<nav class="ks-pager" aria-label="Pages">
  <?php if ($newer): ?><a href="<?= $this->e($newer) ?>">Previous</a><?php else: ?><span aria-disabled="true">Previous</span><?php endif; ?>
  <?php if ($older): ?><a href="<?= $this->e($older) ?>">Next</a><?php else: ?><span aria-disabled="true">Next</span><?php endif; ?>
</nav>
<?php endif; ?>

<div class="ks-grid">
  <section aria-labelledby="add-h" class="ks-panel">
    <h2 id="add-h">Add an Address</h2>
    <form method="post" action="/suppressions/add" class="ks-form">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <label>Email address <input type="email" name="email" required autocomplete="off"></label>
      <label>Note <small>(optional)</small> <input type="text" name="note" maxlength="500"></label>
      <button>Add to Suppression List</button>
    </form>
  </section>
  <section aria-labelledby="imp-h" class="ks-panel">
    <h2 id="imp-h">Import a CSV</h2>
    <form method="post" action="/suppressions/import" enctype="multipart/form-data" class="ks-form">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <label>CSV file <input type="file" name="csv" accept=".csv,text/csv" required aria-describedby="imp-help"></label>
      <p id="imp-help" class="muted">One address per line, or a file with a header row that has an <code>email</code> column (the download from this page works). Up to <?= (int) $maxImportMb ?> MB. Bad lines are skipped and reported.</p>
      <button>Import Addresses</button>
    </form>
  </section>
</div>
