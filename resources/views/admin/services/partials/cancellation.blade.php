{{-- Service page → the client's live request to cancel it: confirm, end the service or decline. --}}
@if (! empty($cancellation))
    @php
        $ownInvoices = $cancellationInvoices['own'];
        $otherInvoices = $cancellationInvoices['other'];
    @endphp
    <section class="card" id="cancellation" style="display:grid;gap:1rem">
        <div class="card-header" style="margin:0"><h2>{{ __('The client asked to cancel this service') }}</h2><x-status :value="$cancellation->status" /></div>
        <dl class="dl">
            <dt>{{ __('When') }}</dt><dd>{{ $cancellation->whenLabel() }}</dd>
            <dt>{{ __('Asked on') }}</dt><dd>{{ $cancellation->created_at->translatedFormat('d M Y H:i') }}</dd>
            <dt>{{ __('Reason') }}</dt><dd style="white-space:pre-line;overflow-wrap:anywhere">{{ $cancellation->reason ?: '—' }}</dd>
        </dl>
        <p class="muted" style="margin:0">{{ __('No new renewal invoices are made while this request is open.') }}</p>
        @if ($otherInvoices->isNotEmpty())
            <p style="margin:0">{{ __('These unpaid invoices also bill other things or have a payment on the way, so check them yourself:') }}
                @foreach ($otherInvoices as $invoice)<a class="mono" href="{{ route('admin.invoices.show', $invoice) }}">{{ $invoice->displayNumber() }}</a>@if (! $loop->last), @endif @endforeach
            </p>
        @endif

        @if ($cancellation->status === \App\Enums\CancellationStatus::Open && $cancellation->isAtPeriodEnd())
            <form method="POST" action="{{ route('admin.cancellations.confirm', $cancellation) }}">
                @csrf
                <button class="btn btn-primary" type="submit"><x-icon name="check" />{{ __('Confirm, and remind me on that day') }}</button>
            </form>
        @endif

        <form method="POST" action="{{ route('admin.cancellations.terminate', $cancellation) }}" style="display:grid;gap:.7rem;justify-items:start" data-confirm="{{ __('End this service now? On a server this deletes the account and all its files. This cannot be undone.') }}">
            @csrf
            @if ($ownInvoices->isNotEmpty())
                <x-checkbox name="cancel_invoices" :label="__('Also cancel its unpaid invoices: :numbers', ['numbers' => $ownInvoices->map->displayNumber()->implode(', ')])" checked />
            @endif
            <button class="btn btn-danger" type="submit">{{ __('End the service now') }}</button>
        </form>

        <details @if ($errors->has('staff_reply')) open @endif>
            <summary>{{ __('Decline the request') }}</summary>
            <form method="POST" action="{{ route('admin.cancellations.decline', $cancellation) }}" style="display:grid;gap:.7rem;margin-top:.7rem">
                @csrf
                <x-textarea name="staff_reply" :label="__('Message to the client')" rows="3" maxlength="2000" required :help="__('They get this by email. The service stays on and renews as before.')" />
                <div><button class="btn" type="submit">{{ __('Decline') }}</button></div>
            </form>
        </details>
    </section>
@endif
