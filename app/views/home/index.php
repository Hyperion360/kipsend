<?php // app/views/home/index.php ?>
<?php $this->layout('layout'); ?>
<h1>Kipsend</h1>
<p>This server sends transactional email for your apps.</p>
<?php if ($isAdmin): ?>
<p><a class="ks-standalone" href="/dashboard">Go to the overview</a></p>
<?php elseif ($loggedIn): ?>
<p>Your account cannot open the dashboard. Ask an administrator for access.</p>
<?php else: ?>
<p><a href="/auth/login">Log in</a> to manage it.</p>
<?php endif; ?>
