<?php // app/src/Mail/ApiBody.php
namespace App\Mail;
use Kip\Http\Request;

/**
 * The kernel parses a JSON body before the controller looks at the API key, so anyone could
 * make this server decode a body of several megabytes. Without a working key there is no
 * body, and the controller answers 401 as it would anyway.
 */
final class ApiBody
{
    public static function forCaller(Request $request, ApiKeys $keys): Request
    {
        // The front controller turns away the API's other spellings, so /v1/ covers every route to it.
        if ($request->body === '' || !str_starts_with($request->path, '/v1/')) return $request;
        if ($keys->authenticate($request->header('authorization')) !== null) return $request;
        return new Request($request->method, $request->path, $request->get, $request->post, $request->cookies, $request->ip, $request->headers, $request->files, '', $request->secure);
    }
}
