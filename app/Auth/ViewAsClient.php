<?php

namespace App\Auth;

use App\Enums\ClientStatus;
use App\Http\Middleware\EnsureStaffTwoFactor;
use App\Models\Admin;
use App\Models\Client;
use App\Support\Activity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Staff open the client area as one client, to see what that client sees.
 *
 * The client is never signed in: the staff session only remembers whose pages to show, and every
 * request checks again that the staff member may still do this (see the ShowClientAreaAsClient
 * middleware). So it ends at once when staff sign out, lose the permission or get a new password.
 * It is for looking only: the middleware refuses everything that would change something.
 */
class ViewAsClient
{
    public const PERMISSION = 'clients.login';

    public const MINUTES = 60;

    private const SESSION_KEY = 'view_as_client';

    private const ATTRIBUTE = 'view_as_client';

    /**
     * Whether this request shows the client area to a staff member instead of the client.
     */
    public static function isActive(?Request $request = null): bool
    {
        return ($request ?? request())->attributes->get(self::ATTRIBUTE) === true;
    }

    /**
     * Closed accounts cannot sign in, so there is nothing to see as them.
     */
    public static function possibleFor(Client $client): bool
    {
        return $client->status !== ClientStatus::Closed && ! $client->isErased();
    }

    public static function start(Request $request, Admin $admin, Client $client): void
    {
        self::stop($request);

        // A client account signed in to this same browser is signed out here, on this device only.
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logoutCurrentDevice();
        }

        $request->session()->forget('password_hash_web');
        $request->session()->put(self::SESSION_KEY, [
            'client_id' => $client->id,
            'admin_id' => $admin->id,
            'proof' => self::proof($admin),
            'expires_at' => now()->addMinutes(self::MINUTES)->timestamp,
        ]);

        Activity::log('client.view_started', "{$admin->name} opened the client area as {$client->name}", $client, $client, $admin);
    }

    /**
     * Stop, and return the client whose pages were shown. Null when nothing was going on.
     */
    public static function stop(Request $request): ?Client
    {
        $view = $request->session()->pull(self::SESSION_KEY);
        $request->attributes->remove(self::ATTRIBUTE);

        if (! is_array($view)) {
            return null;
        }

        $request->session()->forget('password_hash_web');
        $client = Client::query()->find($view['client_id'] ?? null);

        if ($client !== null) {
            $admin = Admin::query()->find($view['admin_id'] ?? null);
            Activity::log('client.view_ended', ($admin?->name ?? 'Staff')." left the client area of {$client->name}", $client, $client, $admin);
        }

        return $client;
    }

    /**
     * Show this request as the client, when a view is going on and is still allowed. A view that is
     * not allowed anymore ends here, before anything of the client is shown.
     */
    public static function apply(Request $request): bool
    {
        $view = $request->session()->get(self::SESSION_KEY);

        if (! is_array($view)) {
            return false;
        }

        $admin = Auth::guard('admin')->user();
        $client = Client::query()->find($view['client_id'] ?? null);

        if (! $admin instanceof Admin
            || $client === null
            || $admin->id !== ($view['admin_id'] ?? null)
            || ! hash_equals(self::proof($admin), (string) ($view['proof'] ?? ''))
            || ($view['expires_at'] ?? 0) < now()->timestamp
            || ! $admin->hasPermission(self::PERMISSION)
            || EnsureStaffTwoFactor::mustSetUp($admin)
            || ! self::possibleFor($client)) {
            self::stop($request);

            return false;
        }

        // The auth.session middleware compares this with the client's password. Without it, a
        // client who picks a new password meanwhile would end the staff session.
        $request->session()->forget('password_hash_web');
        $request->attributes->set(self::ATTRIBUTE, true);
        Auth::guard('web')->setUser($client);

        return true;
    }

    /**
     * Changes with the staff member's password, so a new password ends the view as well.
     */
    private static function proof(Admin $admin): string
    {
        return hash_hmac('sha256', $admin->id.'|'.$admin->getAuthPassword(), (string) config('app.key'));
    }
}
