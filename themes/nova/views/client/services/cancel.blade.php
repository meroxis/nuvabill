@extends('theme::layouts.app')

@section('title', __('Cancel this service'))

@section('content')
    <div class="page-title">
        <div>
            <p class="eyebrow"><a href="{{ route('client.services.show', $service) }}"><bdi>{{ $service->domain ?: $service->product->name }}</bdi></a></p>
            <h1 style="margin-top:.3rem">{{ __('Cancel this service') }}</h1>
        </div>
    </div>

    @if ($live)
        <section class="card" style="display:grid;gap:1rem;max-width:820px">
            <h2 style="font-size:1.05rem;margin:0">{{ __('You asked to cancel this service') }}</h2>
            <dl class="dl">
                <dt>{{ __('Service') }}</dt><dd><bdi>{{ $service->label() }}</bdi></dd>
                <dt>{{ __('When') }}</dt><dd>{{ $live->whenLabel() }}</dd>
                @if ($live->reason)<dt>{{ __('Reason') }}</dt><dd style="white-space:pre-line">{{ $live->reason }}</dd>@endif
            </dl>
            <p class="muted" style="margin:0">{{ __('It no longer renews. Save a copy of your files and emails before it ends, because they are deleted with it.') }}</p>
            <form method="POST" action="{{ route('client.services.cancel.destroy', $service) }}">
                @csrf
                @method('DELETE')
                <button class="btn btn-primary" type="submit">{{ __('Keep this service') }}</button>
            </form>
        </section>
    @elseif (! $canRequest)
        <div class="flash" data-tone="warn"><span>{{ __('Only active or suspended services can be cancelled here. Open a ticket if you need help.') }}</span></div>
    @else
        @if ($declined)
            <div class="flash" data-tone="info"><span>{{ __('We declined your last request: :reply', ['reply' => $declined->staff_reply]) }}</span></div>
        @endif

        <form method="POST" action="{{ route('client.services.cancel.store', $service) }}" class="card" style="display:grid;gap:1.1rem;max-width:820px" data-confirm="{{ __('Ask us to cancel this service?') }}">
            @csrf
            <fieldset style="border:0;margin:0;padding:0;display:grid;gap:.8rem">
                <legend style="font-weight:600;padding:0;margin-bottom:.6rem">{{ __('When should it end?') }}</legend>
                @if ($hasPeriodEnd)
                    <label class="check"><input type="radio" name="timing" value="period_end" @checked(old('timing', 'period_end') === 'period_end')> <span>{{ __('At the end of the paid period, :date', ['date' => $service->next_due_date->translatedFormat('d M Y')]) }}<br><span class="help">{{ __('You keep using it until then.') }}</span></span></label>
                @endif
                <label class="check"><input type="radio" name="timing" value="now" @checked(! $hasPeriodEnd || old('timing') === 'now')> <span>{{ __('As soon as possible') }}<br><span class="help">{{ __('Our team ends it when they handle your request. Days you already paid for are not refunded automatically.') }}</span></span></label>
                @error('timing')<p class="error">{{ $message }}</p>@enderror
            </fieldset>
            <x-textarea name="reason" :label="__('Why are you leaving? (optional)')" rows="4" maxlength="2000" />
            <p class="muted" style="margin:0">{{ __('Save a copy of your files and emails first. When the service ends, they are deleted and cannot be brought back.') }}</p>
            <div class="form-actions">
                <button class="btn btn-danger" type="submit">{{ __('Ask to cancel') }}</button>
                <a class="btn" href="{{ route('client.services.show', $service) }}">{{ __('Keep this service') }}</a>
            </div>
        </form>
    @endif
@endsection
