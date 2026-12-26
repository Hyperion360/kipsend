<?php // app/src/Ops/AdminGuard.php
namespace App\Ops;
use App\Controllers\AuthController;
use Kip\Http\{Request, Response};

/**
 * Keeps the generic /admin row editor away from the tables whose values reach the system:
 * a domain's bounce domain (it ends up in Postfix's maps), a DKIM key's file path (OpenDKIM
 * reads it) and a webhook's URL (the server calls it). The dashboard writes those through
 * its own checks (bounce-domain overlap, key path layout, UrlGuard); the row editor has
 * none of them, so its create and edit forms and their submits are refused for these tables.
 * Browsing, the SQL viewer and deleting rows stay available, except that no view prints the
 * webhooks table, which holds signing secrets. A delete the database refuses
 * (other rows still point at this one) is explained, where the row editor would say 500.
 * The users table stays editable, with the password rule the row editor lacks.
 * No field under /admin takes a list, so a list there is refused.
 */
final class AdminGuard
{
    private const PATH = '#^/admin/(create|store|edit|update)/(domains|dkim_keys|webhooks)(/|$)#';
    /** The views that print a row's values; a webhook's signing secret is shown once, on the dashboard. */
    private const SECRET_VIEWS = '#^/admin/(browse|data|confirmdelete)/webhooks(/|$)#';

    public static function refuse(Request $request): ?Response
    {
        // The row editor casts each value to text, and PHP warns when `?page[]=1` hands it a list.
        if (preg_match('#^/admin(/|$)#', $request->path) === 1 && array_filter([...array_values($request->get), ...array_values($request->post)], 'is_array') !== []) {
            return new Response('A field was sent as a list. Each field takes one value.', 400);
        }
        $password = $request->postStr('password_hash');
        if ($password !== '' && strlen($password) < AuthController::MIN_PASSWORD && $request->method === 'POST' && preg_match('#^/admin/(store|update)/users(/|$)#', $request->path) === 1) {
            return new Response('Password must be at least ' . AuthController::MIN_PASSWORD . ' characters. Go back and choose a longer one.', 422);
        }
        if (preg_match(self::SECRET_VIEWS, $request->path) === 1) {
            return new Response('This table holds signing secrets, so it is not shown here. Webhooks are listed under Webhooks in the dashboard.', 403);
        }
        if (preg_match(self::PATH, $request->path) !== 1) return null;
        return new Response('These tables are changed from the dashboard, which checks their values. The row editor is closed for them.', 403);
    }

    public static function explain(Request $request, Response $response): Response
    {
        if ($response->status !== 500 || $request->method !== 'POST' || !str_starts_with($request->path, '/admin/delete/')) return $response;
        return new Response('That row was not deleted. Usually other records still point to it, such as a domain that still has messages or keys. The server log has the reason.', 409);
    }
}
