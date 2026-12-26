<?php
use App\Dashboard\Fmt;
$this->layout('layout');
$cards = ['sent' => 'Sent', 'delivered' => 'Delivered', 'bounced' => 'Bounced', 'deferred' => 'Deferred', 'complaints' => 'Complaints'];
$max = max(1, ...array_column($days, 'sent'));
$barW = 16; $gap = 4; $h = 140; $w = count($days) * ($barW + $gap);
$bounceRate = Fmt::pct($month['bounced'], $month['sent']);
$complaintRate = Fmt::pct($month['complaints'], $month['delivered']);
$bounceHigh = $month['sent'] > 0 && $month['bounced'] * 100 > $month['sent'] * 5;       // over 5 percent
$complaintHigh = $month['delivered'] > 0 && $month['complaints'] * 1000 > $month['delivered']; // over 0.1 percent
?>
<h1>Dashboard</h1>
<p class="ks-lede">How your mail is doing. Counts follow UTC days, so &ldquo;today&rdquo; starts at midnight UTC.</p>

<div class="ks-grid">
  <section aria-labelledby="today-h" class="ks-panel">
    <h2 id="today-h">Today</h2>
    <dl class="ks-stats">
      <?php foreach ($cards as $key => $label): ?>
      <div><dt><?= $label ?></dt><dd><?= Fmt::num($today[$key]) ?></dd></div>
      <?php endforeach; ?>
    </dl>
  </section>
  <section aria-labelledby="month-h" class="ks-panel">
    <h2 id="month-h">Last 30 Days</h2>
    <dl class="ks-stats">
      <?php foreach ($cards as $key => $label): ?>
      <div><dt><?= $label ?></dt><dd><?= Fmt::num($month[$key]) ?></dd></div>
      <?php endforeach; ?>
    </dl>
  </section>
</div>

<section aria-labelledby="rates-h" class="ks-panel">
  <h2 id="rates-h">Health, Last 30 Days</h2>
  <dl class="ks-stats ks-stats--wide">
    <div>
      <dt>Bounce rate <small>(bounced &divide; sent)</small></dt>
      <dd><?= $bounceRate ?> <?php if ($bounceHigh): ?><span class="ks-badge ks-badge--bad">High, above 5%</span><?php elseif ($month['sent'] > 0): ?><span class="ks-badge ks-badge--ok">Fine</span><?php endif; ?></dd>
    </div>
    <div>
      <dt>Complaint rate <small>(complaints &divide; delivered)</small></dt>
      <dd><?= $complaintRate ?> <?php if ($complaintHigh): ?><span class="ks-badge ks-badge--bad">High, above 0.1%</span><?php elseif ($month['delivered'] > 0): ?><span class="ks-badge ks-badge--ok">Fine</span><?php endif; ?></dd>
    </div>
    <div>
      <dt>Suppressed addresses</dt>
      <dd><a href="/suppressions"><?= Fmt::num($suppressions) ?></a></dd>
    </div>
  </dl>
</section>

<section aria-labelledby="attn-h" class="ks-panel">
  <h2 id="attn-h">Needs Attention</h2>
  <?php if ($pending === [] && $disabled === [] && $paused === [] && $nearLimit === []): ?>
  <p class="ks-empty">Nothing needs attention. Every domain is switched on and no key is close to its daily limit.</p>
  <?php else: ?>
  <ul class="ks-list">
    <?php foreach ($pending as $name): ?>
    <li><span class="ks-badge ks-badge--warn">Pending</span> <strong><?= $this->e($name) ?></strong> cannot send yet. <a href="/domains">Open domains</a></li>
    <?php endforeach; ?>
    <?php foreach ($disabled as $name): ?>
    <li><span class="ks-badge ks-badge--mute">Off</span> <strong><?= $this->e($name) ?></strong> is switched off and sends nothing. <a href="/domains">Open domains</a></li>
    <?php endforeach; ?>
    <?php foreach ($paused as $name): ?>
    <li><span class="ks-badge ks-badge--bad">Paused</span> <strong><?= $this->e($name) ?></strong> is paused and sends nothing until you resume it. <a href="/settings">Open settings</a></li>
    <?php endforeach; ?>
    <?php foreach ($nearLimit as $k): ?>
    <li><span class="ks-badge ks-badge--warn"><?= Fmt::limitLabel($k['used'], $k['limit']) ?></span> <strong><?= $this->e($k['name']) ?></strong> has used <?= Fmt::num($k['used']) ?> of <?= Fmt::num($k['limit']) ?> messages today. <a href="/keys">Open API keys</a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>

<section aria-labelledby="graph-h" class="ks-panel">
  <h2 id="graph-h">Messages per Day</h2>
  <?php if ($month['sent'] === 0 && $queued): ?>
  <p class="ks-empty">Nothing has left this server in the last 30 days. <a href="/messages?status=queued">See the messages still waiting</a></p>
  <?php elseif ($month['sent'] === 0): ?>
  <p class="ks-empty">No mail in the last 30 days. Send one with the API and it will show up here.</p>
  <?php else: ?>
  <figure class="ks-figure">
    <svg viewBox="0 0 <?= $w ?> <?= $h + 20 ?>" role="img" aria-labelledby="graph-t graph-d" class="ks-chart">
      <title id="graph-t">Messages sent per day for the last 30 days</title>
      <desc id="graph-d">A bar for each day. The full bar is messages sent; the red part at the bottom is messages that bounced. The same numbers are in the table below.</desc>
      <line x1="0" y1="<?= $h ?>" x2="<?= $w ?>" y2="<?= $h ?>" class="ks-axis"/>
      <?php foreach ($days as $i => $d):
        $bh = $d['sent'] === 0 ? 0 : max(2, (int) round($d['sent'] / $max * ($h - 4)));
        $bb = $d['bounced'] === 0 || $d['sent'] === 0 ? 0 : min($bh, max(2, (int) round($d['bounced'] / $max * ($h - 4))));
        $x = $i * ($barW + $gap); ?>
      <g>
        <title><?= $this->e($d['day']) ?>: <?= $d['sent'] ?> sent, <?= $d['bounced'] ?> bounced</title>
        <rect x="<?= $x ?>" y="<?= $h - $bh ?>" width="<?= $barW ?>" height="<?= $bh ?>" class="ks-bar"/>
        <?php if ($bb > 0): ?><rect x="<?= $x ?>" y="<?= $h - $bb ?>" width="<?= $barW ?>" height="<?= $bb ?>" class="ks-bar ks-bar--bad"/><?php endif; ?>
      </g>
      <?php endforeach; ?>
    </svg>
    <figcaption class="ks-legend">
      <span><i class="ks-key"></i> Sent</span>
      <span><i class="ks-key ks-key--bad"></i> Bounced (part of sent)</span>
      <span class="muted"><?= $this->e($days[0]['day']) ?> to <?= $this->e($days[count($days) - 1]['day']) ?>, tallest bar is <?= Fmt::num($max) ?> sent</span>
    </figcaption>
  </figure>
  <?php endif; ?>
  <details class="ks-details">
    <summary>Show the daily numbers as a table</summary>
    <div class="ks-tablewrap" tabindex="0" role="region" aria-label="Daily numbers">
      <table>
        <caption class="ks-sr">Messages per day for the last 30 days, newest first</caption>
        <thead><tr><th scope="col">Day (UTC)</th><th scope="col" class="ks-num">Sent</th><th scope="col" class="ks-num">Delivered</th><th scope="col" class="ks-num">Bounced</th><th scope="col" class="ks-num">Deferred</th><th scope="col" class="ks-num">Complaints</th></tr></thead>
        <tbody>
          <?php foreach (array_reverse($days) as $d): ?>
          <tr><th scope="row"><?= $this->e($d['day']) ?></th><td class="ks-num"><?= $d['sent'] ?></td><td class="ks-num"><?= $d['delivered'] ?></td><td class="ks-num"><?= $d['bounced'] ?></td><td class="ks-num"><?= $d['deferred'] ?></td><td class="ks-num"><?= $d['complaints'] ?></td></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </details>
</section>
