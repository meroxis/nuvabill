<x-layouts.admin :title="__('Contacts')">
    <div class="page-head">
        <div>
            <p class="eyebrow"><a href="{{ route('admin.clients.show', $client) }}">{{ $client->name }}</a></p>
            <h1 style="margin-top:.2rem">{{ __('Contacts') }}</h1>
            <p>{{ __('People who get copies of this client’s emails. They cannot sign in, and emails with passwords or codes only go to the client.') }}</p>
        </div>
    </div>

    @include('partials.client-contacts', ['address' => fn (string $action, array $with = []): string => route('admin.clients.contacts.'.$action, ['client' => $client->id] + $with)])
</x-layouts.admin>
