<?php // app/views/layout.php ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $this->e($title ?? 'Kipsend') ?></title>
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 32 32%27%3E%3Crect width=%2732%27 height=%2732%27 fill=%27%231f4f42%27/%3E%3Cpath d=%27M7 10h18v12H7zl9 7 9-7%27 fill=%27none%27 stroke=%27%23fff%27 stroke-width=%272%27/%3E%3C/svg%3E"><!-- inline, so browsers do not request /favicon.ico on every page and log a 404 -->
  <link rel="stylesheet" href="/style.css">
  <style>@media (prefers-reduced-motion: no-preference) { @view-transition { navigation: auto; } }</style>
  <script type="speculationrules">{"prerender": [{"where": {"href_matches": "/*"}, "eagerness": "conservative"}]}</script>
</head>
<body>
  <a class="ks-skip" href="#main">Skip to content</a>
  <header>
    <nav aria-label="Main">
      <a href="/" class="ks-brand">Kipsend</a>
      <?php if ($isAdmin ?? false):
          $links = '';
          foreach (['dashboard' => 'Overview', 'messages' => 'Messages', 'suppressions' => 'Suppressions', 'keys' => 'API Keys', 'domains' => 'Domains', 'webhooks' => 'Webhooks', 'provider' => 'Provider', 'settings' => 'Settings', 'admin' => 'Admin'] as $slug => $label) {
              $links .= '<a href="/' . $slug . '"' . (($current ?? '') === $slug ? ' aria-current="page"' : '') . '>' . $label . '</a>';
          }
          // Twice: a row on wide screens, behind "Menu" on a phone. The style sheet shows one. ?>
      <div class="ks-links"><?= $links ?></div>
      <details class="ks-menu"><summary>Menu</summary><div><?= $links ?></div></details>
      <?php endif; ?>
      <?php if (($loggedIn ?? false) && isset($csrf)): ?>
      <form method="post" action="/auth/logout">
        <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
        <button>Log out</button>
      </form>
      <?php elseif (!($noAccountLink ?? false)): ?>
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
