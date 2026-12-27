@extends('theme::layouts.app')

@section('title', __('Cart'))

@section('content')
    <div class="page-title"><div><h1>{{ __('Your cart') }}</h1></div></div>

    @if ($lines->isEmpty())
        <div class="card empty">
            <strong>{{ __('Your cart is empty') }}</strong>{{ __('Choose a plan in the store to get started.') }}
            <div style="margin-top:1rem"><a class="btn btn-primary" href="{{ route('store.index') }}">{{ __('Go to the store') }}</a></div>
        </div>
    @else
        <div class="two-col">
            <section class="card card-flush">
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>{{ __('Item') }}</th><th class="end">{{ __('Due today') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($lines as $line)
                        <tr>
                            <td>
                                <b>{{ $line->title() }}</b>
                                <div class="muted" style="font-size:.85rem">{{ $line->summary() }}@if ($line->setupFee) · {{ __('includes :fee setup', ['fee' => money($line->setupFee, $currency)]) }}@endif</div>
                                @foreach ($line->addons as $addon)
                                    <div class="muted" style="font-size:.85rem">+ {{ $addon['name'] }} · {{ money($addon['price'] + $addon['setup_fee'], $currency) }}</div>
                                @endforeach
                                @foreach ($line->resources as $resource)
                                    <div class="muted" style="font-size:.85rem">+ <bdi>{{ $resource['text'] }}</bdi> · {{ money($resource['price'] + $resource['setup_fee'], $currency) }}@if ($resource['setup_fee'] > 0) · {{ __('includes :fee setup', ['fee' => money($resource['setup_fee'], $currency)]) }}@endif</div>
                                @endforeach
                                @if ($line->discount)
                                    <div style="font-size:.85rem;color:var(--nb-good)">{{ __('Coupon: -:amount', ['amount' => money($line->discount, $currency)]) }}</div>
                                @endif
                            </td>
                            <td class="end num">{{ money($line->dueToday(), $currency) }}</td>
                            <td class="end">
                                <form method="POST" action="{{ route('cart.destroy', $line->index) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-ghost" type="submit" aria-label="{{ __('Remove :item', ['item' => trim($line->title().' '.$line->domain)]) }}"><x-icon name="x" /></button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </section>

            <aside class="card summary">
                @include('theme::partials.coupon-form')
                @if ($discount)
                    <div class="summary-row" style="color:var(--nb-good)"><span>{{ __('You save') }}</span><span class="num">-{{ money($discount, $currency) }}</span></div>
                @endif
                @if ($tax['label'])
                    <div class="summary-row"><span>{{ $tax['inclusive'] ? __(':tax included', ['tax' => $tax['label']]) : $tax['label'] }}</span><span class="num">{{ money($tax['tax'], $currency) }}</span></div>
                @endif
                <div class="summary-row total"><span>{{ __('Total due today') }}</span><span class="num">{{ money($total, $currency) }}</span></div>
                @foreach ($renewals ?? [] as $renewal)
                    <p class="muted summary-note" style="margin:0"><bdi>{{ $renewal }}</bdi></p>
                @endforeach
                <a class="btn btn-primary btn-block" href="{{ route('checkout.show') }}">{{ __('Continue to checkout') }}</a>
                <a class="btn btn-block btn-ghost" href="{{ route('store.index') }}">{{ __('Keep shopping') }}</a>
            </aside>
        </div>
    @endif
@endsection
