<?php

namespace App\Http\Middleware;

use App\Auth\EmailConfirmation;
use App\Auth\ViewAsClient;
use App\Models\Client;
use App\Support\Demo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps new clients who did not confirm their email address yet out of the client area, when staff
 * chose "Required" in Settings → Security. They can still pay, and correct their address.
 */
class EnsureClientEmailConfirmed
{
    /**
     * Pages that stay open: their account (to correct the address), and invoices with everything
     * around paying them, so a new order is never left unpaid because of this.
     */
    private const OPEN_ROUTES = ['client.account.*', 'client.email.*', 'client.invoices.*', 'client.credit-notes.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $client = $request->user('web');

        if (! $client instanceof Client
            || ! EmailConfirmation::blocks($client)
            || $request->routeIs(...self::OPEN_ROUTES)
            || ViewAsClient::isActive($request)
            || Demo::isEnabled()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => __('Please confirm your email address first.')], 403);
        }

        // Keep messages such as "Thank you! Order #12 is placed." for the next page.
        $request->session()->reflash();

        return redirect()->route('client.email.notice');
    }
}
