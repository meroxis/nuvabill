<x-layouts.admin :title="__('Cancellation requests')">
    <div class="page-head">
        <div>
            <p class="eyebrow"><a href="{{ route('admin.services.index') }}">{{ __('Services') }}</a></p>
            <h1 style="margin-top:.2rem">{{ __('Cancellation requests') }}</h1>
            <p>{{ __('Clients who asked to cancel a service. Nothing ends until you end it.') }}</p>
        </div>
    </div>

    <div class="filters">
        @foreach (['waiting' => __('Waiting for you'), 'planned' => __('Planned'), 'all' => __('All')] as $key => $label)
            <a class="chip" href="{{ route('admin.cancellations.index', $key === 'waiting' ? [] : ['show' => $key]) }}" @if ($show === $key) aria-current="true" @endif>{{ $label }}@if ($key === 'waiting' && $waiting > 0) ({{ $waiting }})@endif</a>
        @endforeach
    </div>

    <section class="card card-flush">
        @if ($requests->isEmpty())
            <div class="empty"><strong>{{ __('No requests') }}</strong>{{ __('When a client asks to cancel a service, it shows here.') }}</div>
        @else
            <div class="table-wrap"><table class="table">
                <thead><tr><th>{{ __('Service') }}</th><th>{{ __('Client') }}</th><th>{{ __('When') }}</th><th>{{ __('Reason') }}</th><th>{{ __('Status') }}</th></tr></thead>
                <tbody>
                @foreach ($requests as $item)
                    <tr>
                        <td><a class="row-link" href="{{ route('admin.services.show', $item->service) }}">{{ $item->service->domain ?: $item->service->product->name }}</a><div class="faint" style="font-size:.8rem">{{ $item->service->product->name }}</div></td>
                        <td>{{ $item->client->name }}</td>
                        <td style="min-width:190px">{{ $item->whenLabel() }}<div class="faint" style="font-size:.8rem">{{ __('Asked :time', ['time' => $item->created_at->diffForHumans()]) }}</div></td>
                        <td style="min-width:180px;max-width:280px;overflow-wrap:anywhere">{{ \Illuminate\Support\Str::limit((string) $item->reason, 120) ?: '—' }}</td>
                        <td><x-status :value="$item->status" />@if ($item->admin)<div class="faint" style="font-size:.8rem">{{ $item->admin->name }}</div>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            {{ $requests->links() }}
        @endif
    </section>
</x-layouts.admin>
