<?php $this->layout('layout'); ?>
<h1><?= $this->e($title) ?></h1>
<?php if ($unsubscribeLink): ?>
<p>This unsubscribe link is too old, or part of it is missing. Ask the sender to remove you.</p>
<?php else: ?>
<p>Nothing is at this address.</p>
<p><a class="ks-standalone" href="/">Go to the start page</a></p>
<?php endif; ?>
