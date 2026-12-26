<?php // app/views/layout.php ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $this->e($title ?? 'Kipsend') ?></title>
  <link rel="icon" href="data:,"><!-- empty data icon: without it browsers request /favicon.ico on every page and log a 404 -->
  <link rel="stylesheet" href="/style.css">
  <style>@media (prefers-reduced-motion: no-preference) { @view-transition { navigation: auto; } }</style>
  <script type="speculationrules">{"prerender": [{"where": {"href_matches": "/*"}, "eagerness": "conservative"}]}</script>
</head>
<body>
  <a class="ks-skip" href="#main">Skip to content</a>
  <header>
    <nav aria-label="Main">
      <a href="/" class="ks-brand">Kipsend</a>
      <?php if ($isAdmin ?? false): ?>
      <?php foreach (['dashboard' => 'Overview', 'messages' => 'Messages', 'suppressions' => 'Suppressions', 'keys' => 'API Keys', 'domains' => 'Domains', 'webhooks' => 'Webhooks', 'provider' => 'Provider', 'settings' => 'Settings'] as $slug => $label): ?>
      <a href="/<?= $slug ?>"<?= ($current ?? '') === $slug ? ' aria-current="page"' : '' ?>><?= $label ?></a>
      <?php endforeach; ?>
      <a href="/admin">Admin</a>
      <?php endif; ?>
      <?php if (($loggedIn ?? false) && isset($csrf)): ?>
      <form method="post" action="/auth/logout">
        <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
        <button>Log out</button>
      </form>
      <?php else: ?>
      <a href="/auth/login">Log in</a>
      <?php endif; ?>
    </nav>
  </header>
  <main id="main"<?= ($wide ?? false) ? ' class="wide"' : '' ?>>
    <?php if (!empty($flash)): ?>
    <p class="ks-flash ks-flash--<?= $this->e($flash['kind']) ?>" role="<?= $flash['kind'] === 'error' ? 'alert' : 'status' ?>"><?= $this->e($flash['text']) ?></p>
    <?php endif; ?>
    <?= $content ?>
  </main>
</body>
</html>
