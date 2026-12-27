<?php

namespace App\Http\Controllers\Client;

use App\Auth\EmailConfirmation;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Confirm your email address": the page that asks for it, a new link, and the link itself.
 */
class EmailConfirmationController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        $client = $request->user('web');

        return EmailConfirmation::isWaiting($client)
            ? view('theme::client.confirm-email', ['client' => $client])
            : redirect()->route('client.dashboard');
    }

    public function send(Request $request, EmailConfirmation $confirmation): RedirectResponse
    {
        $client = $request->user('web');

        if (EmailConfirmation::mode() === EmailConfirmation::OFF || $client->email_verified_at !== null) {
            return back();
        }

        return $confirmation->send($client)
            ? back()->with('status', __('We sent a new link to :email. Look in your spam folder too.', ['email' => $client->email]))
            : back()->with('error', __('We could not send a link right now. Wait a minute, then try again.'));
    }

    public function verify(Request $request, EmailConfirmation $confirmation, string $id, string $hash): RedirectResponse
    {
        $client = $request->user('web');

        if ($confirmation->confirm($request, $client, $id, $hash)) {
            return redirect()->route('client.dashboard')->with('status', __('Thank you! Your email address is confirmed.'));
        }

        return redirect()->route(EmailConfirmation::isWaiting($client) ? 'client.email.notice' : 'client.dashboard')
            ->with('error', __('This link is too old, or it belongs to another account or address. Ask for a new one.'));
    }
}
