{{-- A client's contacts with the form to add or change one, for the client area and the admin area. $address makes the address of each action. --}}
<div class="two-col grid-2">
    <section class="card" style="display:grid;gap:.9rem;align-content:start;min-width:0">
        <h2 style="font-size:1.05rem">{{ __('Contacts') }}</h2>
        @forelse ($contacts as $contact)
            <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:space-between;align-items:center;border-top:1px solid var(--nb-line);padding-top:.8rem">
                <div style="min-width:0;overflow-wrap:anywhere">
                    <b><bdi>{{ $contact->name }}</bdi></b>
                    <div class="muted" style="font-size:.88rem"><bdi>{{ $contact->email }}</bdi>@if ($contact->phone) · <bdi>{{ $contact->phone }}</bdi>@endif</div>
                    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:.35rem">
                        @forelse ($contact->getsLabels() as $label)<x-pill tone="info">{{ $label }}</x-pill>@empty<x-pill>{{ __('No emails') }}</x-pill>@endforelse
                    </div>
                </div>
                <div style="display:flex;gap:6px">
                    <a class="btn btn-sm" href="{{ $address('index', ['edit' => $contact->id]) }}#contact-form">{{ __('Edit') }}</a>
                    <form method="POST" action="{{ $address('destroy', ['contact' => $contact->id]) }}" data-confirm="{{ __('Remove :name? They will not get any more emails.', ['name' => $contact->name]) }}">
                        @csrf
                        @method('DELETE')
                        <button class="btn btn-sm" type="submit" aria-label="{{ __('Remove :name', ['name' => $contact->name]) }}"><x-icon name="trash" /></button>
                    </form>
                </div>
            </div>
        @empty
            <p class="muted" style="margin:0">{{ __('No contacts yet.') }}</p>
        @endforelse
    </section>

    <form method="POST" action="{{ $editing ? $address('update', ['contact' => $editing->id]) : $address('store') }}" class="card" id="contact-form" style="display:grid;gap:1rem;align-content:start;scroll-margin-top:90px">
        @csrf
        @if ($editing) @method('PUT') @endif
        <h2 style="font-size:1.05rem">{{ $editing ? __('Edit :name', ['name' => $editing->name]) : __('Add a contact') }}</h2>
        <x-input name="name" :label="__('Name')" :value="$editing?->name" required maxlength="150" autocomplete="off" />
        <x-input name="email" type="email" :label="__('Email')" :value="$editing?->email" required maxlength="190" autocomplete="off" />
        <x-input name="phone" type="tel" :label="__('Phone')" :value="$editing?->phone" maxlength="40" autocomplete="off" />
        <fieldset style="border:0;padding:0;margin:0;display:grid;gap:.5rem">
            <legend class="label" style="margin-bottom:.4rem">{{ __('Send copies of') }}</legend>
            <x-checkbox name="gets_billing" :label="__('Billing emails')" :help="__('Orders, invoices, reminders, payments and quotes.')" :checked="$editing ? $editing->gets_billing : true" />
            <x-checkbox name="gets_services" :label="__('Service emails')" :help="__('Suspensions, plan changes and domain renewals.')" :checked="(bool) $editing?->gets_services" />
            <x-checkbox name="gets_support" :label="__('Support emails')" :help="__('Tickets and the replies to them.')" :checked="(bool) $editing?->gets_support" />
        </fieldset>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit">{{ $editing ? __('Save contact') : __('Add contact') }}</button>
            @if ($editing)<a class="btn" href="{{ $address('index') }}">{{ __('Cancel') }}</a>@endif
        </div>
    </form>
</div>
