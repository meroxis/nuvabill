<?php

namespace App\Http\Controllers\Admin;

use App\Auth\ViewAsClient;
use App\Http\Controllers\Controller;
use App\Models\Client;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "View as client" on the client page, and the way back.
 */
class ViewAsClientController extends Controller
{
    public function store(Request $request, Client $client): RedirectResponse
    {
        if (! ViewAsClient::possibleFor($client)) {
            return back()->with('error', __('This account is closed, so there is no client area to see.'));
        }

        ViewAsClient::start($request, $request->user('admin'), $client);

        return redirect()->route('client.dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $client = ViewAsClient::stop($request);

        return $client !== null && $request->user('admin')->hasPermission('clients.view')
            ? redirect()->route('admin.clients.show', $client)
            : redirect()->route('admin.dashboard');
    }
}
