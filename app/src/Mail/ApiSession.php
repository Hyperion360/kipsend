<?php // app/src/Mail/ApiSession.php
namespace App\Mail;
use Kip\{Http\Request, Session};

/**
 * Picks the session for a request. The kernel checks a CSRF token on every
 * non-GET request, and reading the token starts a lazy session and sets a
 * PHPSESSID cookie. The bearer-token API has no use for either, so /v1 gets a
 * throwaway in-memory session that never touches a cookie or a session file.
 * The kernel's header-based cross-site check still applies.
 */
final class ApiSession
{
    public static function for(Request $request, Session $lazy): Session
    {
        // /u is the unsubscribe endpoint mail providers call with no cookies at all.
        if ($request->path === '/v1' || str_starts_with($request->path, '/v1/') || str_starts_with($request->path, '/u/')) {
            $store = [];
            return new Session($store);
        }
        return $lazy;
    }
}
