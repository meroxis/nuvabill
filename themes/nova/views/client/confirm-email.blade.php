@extends('theme::layouts.app')

@section('title', __('Confirm your email address'))

@section('content')
    <section class="card" style="max-width:560px;margin-inline:auto;display:grid;gap:1rem">
        <h1 style="font-size:1.35rem">{{ __('Confirm your email address') }}</h1>
        <p style="margin:0;overflow-wrap:anywhere">{{ __('We sent a link to :email. Open it to finish setting up your account.', ['email' => $client->email]) }}</p>
        <p class="muted" style="margin:0;font-size:.9rem">{{ __('You can already see and pay your invoices.') }}</p>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="POST" action="{{ route('client.email.send') }}">
                @csrf
                <button class="btn btn-primary" type="submit"><x-icon name="mail" />{{ __('Send the link again') }}</button>
            </form>
            <a class="btn" href="{{ route('client.account.edit') }}">{{ __('Change my email address') }}</a>
            <a class="btn" href="{{ route('client.invoices.index') }}">{{ __('Invoices') }}</a>
        </div>
    </section>
@endsection
