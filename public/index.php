<?php // skeleton/public/index.php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../config.php';
$config['views'] = $config['app_dir'] . '/views';

ob_start(); // lazy session may start mid-render; nothing may flush before headers

// One https rule for the whole app (session cookie Secure flag here,
// Request::$secure in the kernel): Request::secureFromServer.
$https = Kip\Http\Request::secureFromServer(trustedProxy: $config['trusted_proxy']);

// Unsubscribe links are /u/{token}, which the router would read as an action name.
$_SERVER['REQUEST_URI'] = App\Mail\UnsubscribeTokens::routeUri($_SERVER['REQUEST_URI'] ?? '/');

$request = Kip\Http\Request::fromGlobals(trustedProxy: $config['trusted_proxy']);
// The router studly-cases a path segment, so /v-1 and /v_1 would reach the API too, past everything
// written for /v1: the body guard, the cookie-less session and the nginx limits.
if (preg_match('#^/v[-_]1(/|$)#', $request->path)) { (new Kip\Http\Response('Page not found', 404))->send(); ob_end_flush(); exit; }
$session = App\Mail\ApiSession::for($request, Kip\Session::lazy(new Kip\SessionStarter($https, $config['session_cookie_samesite'] ?? 'Lax')));
// The /admin row editor has none of the dashboard's checks, so it is closed for the tables that need them.
// A signed-out visitor is not told any of that: the app sends them to sign in.
if (($refused = App\Ops\AdminGuard::refuse($request)) !== null && $session->get('user_id') !== null) { $refused->send(); ob_end_flush(); exit; }
$app = new Kip\App($config, $session);
$app->container->instance(App\Mail\Sendmail::class, new App\Mail\Sendmail($config['kipsend']['sendmail']));
$app->container->instance(App\Provider\ProviderConfig::class, App\Provider\ProviderConfig::fromConfig($config['kipsend']));
// The hourly per-recipient cap comes from config, which the container cannot inject.
$c = $app->container;
// The signing secret and base URL come from config, which the container cannot inject.
$c->instance(App\Mail\UnsubscribeTokens::class, new App\Mail\UnsubscribeTokens($config['kipsend']['secret'] ?? null, $config['base_url']));
// Events from the provider are applied in relay mode. Bound first: the SendService factory asks for this one.
$c->instance(App\Mail\Bounce\LogProcessor::class, new App\Mail\Bounce\LogProcessor(
    $c->make(Kip\Database::class), new App\Mail\Suppressions($c->make(Kip\Database::class)), null,
    App\Provider\ProviderConfig::fromConfig($config['kipsend'])->isRelay()
));
$c->instance(App\Mail\SendService::class, App\Mail\SendServiceFactory::make($c, $config['kipsend']));
$c->instance(App\Mail\Retry::class, App\Mail\SendServiceFactory::retry($c, $config['kipsend']));
// The verifier reads signing certs through the store's cache.
$c->instance(App\Provider\SnsVerifier::class, new App\Provider\SnsVerifier([$c->make(App\Provider\ProviderStore::class), 'cert']));
$c->instance(App\Ops\Services::class, new App\Ops\Services($c->make(Kip\Database::class), $config));
// The kernel parses a JSON body before the controller checks the key; no working key, no body.
$request = App\Mail\ApiBody::forCaller($request, $c->make(App\Mail\ApiKeys::class));
$response = App\Ops\AdminGuard::explain($request, $app->handle($request, $session));
App\Ops\AdminGuard::resync($request, $response, $c->make(App\Ops\Services::class));
App\Ops\NotFoundPage::show($request, $response, $c->make(Kip\View::class))->send();
ob_end_flush();
// Work queued with App::defer() runs after the response is out. Under PHP-FPM the
// connection closes first, so the client never waits on it.
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
$app->runDeferred();
