<?php // app/src/Ops/NotFoundPage.php
namespace App\Ops;
use Kip\View;
use Kip\Http\{Request, Response};

/**
 * The framework answers an unknown address, and a dead unsubscribe link, with the bare words
 * "Page not found". A person in a browser gets a page instead; programs keep the short answer.
 */
final class NotFoundPage
{
    public static function show(Request $request, Response $response, View $view): Response
    {
        // Programs, a provider's one-click unsubscribe among them, do not ask for text/html.
        if ($response->status !== 404 || $response->body !== 'Page not found'
            || !str_contains((string) $request->header('accept'), 'text/html')) return $response;
        $link = str_starts_with($request->path, '/u/');
        return new Response($view->render('errors/not_found', [
            'title' => $link ? 'This Link Does Not Work' : 'Page Not Found', 'unsubscribeLink' => $link, 'noAccountLink' => true,
        ]), 404);
    }
}
