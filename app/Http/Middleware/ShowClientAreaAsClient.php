<?php

namespace App\Http\Middleware;

use App\Auth\ViewAsClient;
use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * While staff view the client area as a client (ViewAsClient): shows the pages as that client,
 * refuses everything that would change something or hand out access, and puts a bar with the way
 * back on every page, whatever theme is used. The admin area works as usual meanwhile.
 *
 * Runs before the sign-in checks (see the middleware priority in bootstrap/app.php).
 */
class ShowClientAreaAsClient
{
    /**
     * Forms that only work out a price.
     */
    private const OPEN_FORMS = ['store.api.quote', 'client.services.resources.quote', 'client.logout'];

    /**
     * Pages that do something, or hand out a file or access, when they are opened.
     */
    private const CLOSED_PAGES = [
        'client.account.data', 'client.account.payment-methods.return', 'client.email.verify', 'client.invoices.return',
        'client.services.console', 'client.social.*', 'preview.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || $request->routeIs('admin.*') || ! ViewAsClient::apply($request)) {
            return $next($request);
        }

        $refused = $request->isMethodSafe()
            ? $request->routeIs(...self::CLOSED_PAGES)
            : ! $request->routeIs(...self::OPEN_FORMS);

        if ($refused) {
            $message = __('You are only viewing as this client, so nothing was changed.');

            return $request->expectsJson()
                ? response()->json(['message' => $message], 403)
                : redirect()->route('client.dashboard')->with('error', $message);
        }

        return $this->withBar($request, $next($request));
    }

    private function withBar(Request $request, Response $response): Response
    {
        if (! ViewAsClient::isActive($request)
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse
            || ! str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')) {
            return $response;
        }

        $html = (string) $response->getContent();
        $end = strripos($html, '</body>');

        if ($end !== false) {
            // In the staff member's language, while the page is in the client's.
            $bar = Locales::in(Locales::forRequest($request, true), fn (): string => view('partials.view-as-client-bar', ['client' => $request->user('web')])->render());
            $response->setContent(substr($html, 0, $end).$bar.substr($html, $end));
        }

        return $response;
    }
}
