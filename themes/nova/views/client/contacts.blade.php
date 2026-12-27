@extends('theme::layouts.app')

@section('title', __('Contacts'))

@section('content')
    <div class="page-title"><div><h1>{{ __('Contacts') }}</h1><p>{{ __('Other people who get copies of your emails, such as your bookkeeper. They cannot sign in, and emails with passwords or codes only go to you.') }}</p></div></div>

    @include('partials.client-contacts', ['address' => fn (string $action, array $with = []): string => route('client.account.contacts.'.$action, $with)])
@endsection
