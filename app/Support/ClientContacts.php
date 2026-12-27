<?php

namespace App\Support;

use App\Mail\TemplateMailer;
use App\Models\Client;
use App\Models\ClientContact;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and removes a client's extra contacts, for the client area and the admin area.
 */
class ClientContacts
{
    public function __construct(private TemplateMailer $mailer) {}

    /**
     * Save the contact form: a new contact, or changes to $contact.
     */
    public function save(Request $request, Client $client, ?ClientContact $contact = null): ClientContact
    {
        // Emails are saved in lowercase, so the check for a double compares them that way.
        $request->merge(['email' => is_string($request->input('email')) ? Str::lower(trim($request->input('email'))) : null]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => [
                'required', 'string', 'email', 'max:190', Rule::notIn([$client->email]),
                Rule::unique('client_contacts', 'email')->where('client_id', $client->id)->ignore($contact?->id),
            ],
            'phone' => ['nullable', 'string', 'max:40'],
            'gets_billing' => ['sometimes', 'boolean'],
            'gets_services' => ['sometimes', 'boolean'],
            'gets_support' => ['sometimes', 'boolean'],
        ], ['email.not_in' => __('The account itself already gets every email at this address.')]);

        return DB::transaction(function () use ($client, $contact, $data): ClientContact {
            // One at a time per client, so forms sent at the same moment cannot pass the limit.
            Client::query()->whereKey($client->id)->lockForUpdate()->first();

            if ($contact === null && $client->contacts()->count() >= ClientContact::MAX_PER_CLIENT) {
                throw ValidationException::withMessages(['email' => __('You can add up to :count contacts.', ['count' => ClientContact::MAX_PER_CLIENT])]);
            }

            $isNew = $contact === null;
            $contact ??= new ClientContact(['email' => $data['email']]);
            $contact->client_id = $client->id;
            $contact->fill($data)->save();

            Activity::log($isNew ? 'client.contact_added' : 'client.contact_updated', "Contact {$contact->name} <{$contact->email}> ".($isNew ? 'added' : 'changed'), $client, $client);

            return $contact;
        });
    }

    public function delete(ClientContact $contact): void
    {
        $client = $contact->client;
        $contact->delete();

        Activity::log('client.contact_removed', "Contact {$contact->name} <{$contact->email}> removed", $client, $client);
    }

    /**
     * Tell the client that a new address gets copies of their emails, so they hear about it even
     * when someone else added it.
     */
    public function tellClient(Client $client, ClientContact $contact): void
    {
        $locale = Locales::forClient($client);

        // Values go in as placeholders, so a name can never add a link to this email.
        $this->mailer->sendText((string) $client->email, $client->name, __('A contact was added to your account', [], $locale), implode("\n\n", [
            __('Hi :name,', ['name' => '{{ client.first_name }}'], $locale),
            __(':email now gets copies of emails about your :company account.', ['email' => '{{ contact.email }}', 'company' => '{{ company.name }}'], $locale),
            __('If you did not make this change, contact us right away: someone else may be using your account.', [], $locale),
        ]), ['client' => TemplateMailer::clientContext($client), 'contact' => ['email' => $contact->email]]);
    }
}
