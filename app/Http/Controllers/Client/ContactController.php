<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\ClientContact;
use App\Support\ClientContacts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The client's extra contacts: people who get copies of the emails chosen for them.
 */
class ContactController extends Controller
{
    public function index(Request $request): View
    {
        $contacts = $request->user('web')->contacts()->orderBy('name')->get();

        return view('theme::client.contacts', [
            'contacts' => $contacts,
            'editing' => $contacts->firstWhere('id', $request->integer('edit')),
        ]);
    }

    public function store(Request $request, ClientContacts $contacts): RedirectResponse
    {
        $client = $request->user('web');
        $contacts->tellClient($client, $contacts->save($request, $client));

        return redirect()->route('client.account.contacts.index')->with('status', __('Contact added.'));
    }

    public function update(Request $request, ClientContact $contact, ClientContacts $contacts): RedirectResponse
    {
        $client = $request->user('web');
        abort_unless($contact->client_id === $client->id, 404);

        $before = $contact->email;
        $contact = $contacts->save($request, $client, $contact);

        if ($contact->email !== $before) {
            $contacts->tellClient($client, $contact);
        }

        return redirect()->route('client.account.contacts.index')->with('status', __('Contact saved.'));
    }

    public function destroy(Request $request, ClientContact $contact, ClientContacts $contacts): RedirectResponse
    {
        abort_unless($contact->client_id === $request->user('web')->id, 404);
        $contacts->delete($contact);

        return redirect()->route('client.account.contacts.index')->with('status', __('Contact removed.'));
    }
}
