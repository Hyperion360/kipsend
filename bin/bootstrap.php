<?php
// bin/bootstrap.php: what the Kipsend commands share. Require it after the autoloader, and inside
// any try block that turns a database failure into an exit code. It loads the settings, opens the
// database, applies pending migrations and returns [$config, $db, $app].
declare(strict_types=1);

/** A signal only sets the flag. A daemon loop checks it between passes, so none is cut in half. */
function kipsendStopOnSignal(bool &$stop): void
{
    if (!function_exists('pcntl_async_signals')) return;
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $sig) pcntl_signal($sig, function () use (&$stop): void { $stop = true; });
}

return (static function (): array {
    $config = require __DIR__ . '/../config.php';
    $app = new Kip\App($config + ['views' => $config['app_dir'] . '/views']);
    $db = $app->container->make(Kip\Database::class);
    (new Kip\Migrations\Migrator($db, $config['app_dir'] . '/migrations'))->migrate();
    return [$config, $db, $app];
})();
