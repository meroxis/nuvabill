<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientContact;
use App\Support\ClientContacts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A client's extra contacts, managed by staff.
 */
class ClientContactController extends Controller
{
    public function index(Request $request, Client $client): View
    {
        $contacts = $client->contacts()->orderBy('name')->get();

        return view('admin.clients.contacts', [
            'client' => $client,
            'contacts' => $contacts,
            'editing' => $contacts->firstWhere('id', $request->integer('edit')),
        ]);
    }

    public function store(Request $request, Client $client, ClientContacts $contacts): RedirectResponse
    {
        abort_if($client->isErased(), 404);
        $contacts->save($request, $client);

        return redirect()->route('admin.clients.contacts.index', $client)->with('status', __('Contact added.'));
    }

    public function update(Request $request, Client $client, ClientContact $contact, ClientContacts $contacts): RedirectResponse
    {
        abort_unless($contact->client_id === $client->id, 404);
        $contacts->save($request, $client, $contact);

        return redirect()->route('admin.clients.contacts.index', $client)->with('status', __('Contact saved.'));
    }

    public function destroy(Client $client, ClientContact $contact, ClientContacts $contacts): RedirectResponse
    {
        abort_unless($contact->client_id === $client->id, 404);
        $contacts->delete($contact);

        return redirect()->route('admin.clients.contacts.index', $client)->with('status', __('Contact removed.'));
    }
}
