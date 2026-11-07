<?php $this->layout('layout'); ?>
<h1>Unsubscribe <?= $this->e($email) ?>?</h1>
<p>You will stop receiving email from this sender at this address.</p>
<form method="post">
  <button>Unsubscribe</button>
</form>
