<?php $this->layout('layout'); ?>
<h1>Not Found</h1>
<p>There is no <?= $this->e($what) ?> with that ID. It may have been removed.</p>
<p><a class="ks-standalone" href="<?= $this->e($back) ?>">Back to the list</a></p>
