<?php // app/src/Ops/AdminGuard.php
namespace App\Ops;
use Kip\Http\{Request, Response};

/**
 * Keeps the generic /admin row editor away from the tables whose values reach the system:
 * a domain's bounce domain (it ends up in Postfix's maps), a DKIM key's file path (OpenDKIM
 * reads it) and a webhook's URL (the server calls it). The dashboard writes those through
 * its own checks (bounce-domain overlap, key path layout, UrlGuard); the row editor has
 * none of them, so its create and edit forms and their submits are refused for these tables.
 * Browsing, the SQL viewer and deleting rows stay available.
 */
final class AdminGuard
{
    private const PATH = '#^/admin/(create|store|edit|update)/(domains|dkim_keys|webhooks)(/|$)#';

    public static function refuse(Request $request): ?Response
    {
        if (preg_match(self::PATH, $request->path) !== 1) return null;
        return new Response('These tables are changed from the dashboard, which checks their values. The row editor is closed for them.', 403);
    }
}
