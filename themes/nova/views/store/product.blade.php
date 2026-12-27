@extends('theme::layouts.app')

@section('title', $product->name)

@section('content')
    @php
        $features = collect(\App\Seo\SeoText::featureLines($product->description));
        $selectedCycle = old('billing_cycle', $prices->first()?->billing_cycle->value);
        $canOrder = $inStock && $prices->isNotEmpty();
        // The price of the first choice is in the page, so it shows at once and without JavaScript.
        $quote = $canOrder && is_string($selectedCycle)
            ? app(\App\Http\Controllers\Store\QuickOrderController::class)->firstQuote($product->id, $selectedCycle)
            : null;
        $order = [
            'cycle' => $selectedCycle,
            'quote' => $quote,
            'url' => $canOrder ? route('store.api.quote', absolute: false) : null,
        ];
    @endphp

    <div class="page-title">
        <div>
            <p class="eyebrow"><a href="{{ route('store.group', $group) }}"><bdi>{{ $group->name }}</bdi></a></p>
            <h1 style="margin-top:.3rem"><bdi>{{ $product->name }}</bdi>@if ($product->is_recommended) <x-pill tone="accent" style="vertical-align:middle">{{ __('Recommended') }}</x-pill>@endif</h1>
        </div>
    </div>

    <div class="two-col" x-data="orderQuote(@js($order))">
        <form method="POST" action="{{ route('cart.store') }}" id="order-form" class="card" style="display:grid;gap:1.2rem"
              x-ref="form" x-on:input="changed()" x-on:change="changed()" x-on:resource-change="changed()">
            @csrf
            <input type="hidden" name="product_id" value="{{ $product->id }}">

            @if (! $inStock)
                <div class="flash" data-tone="warn">{{ __('This plan is sold out right now.') }}</div>
            @endif

            <fieldset style="border:0;padding:0;margin:0;display:grid;gap:.6rem">
                <legend class="label" style="margin-bottom:.5rem">{{ __('How often do you want to pay?') }}</legend>
                <div class="cycle-options">
                    @foreach ($prices as $price)
                        <label class="cycle-option">
                            <input type="radio" name="billing_cycle" value="{{ $price->billing_cycle->value }}" x-model="cycle" @checked($selectedCycle === $price->billing_cycle->value)>
                            <span>{{ $price->billing_cycle->label() }}</span>
                            <b>{{ $price->price === 0 ? __('Free') : money($price->price, $currency) }}</b>
                            @if ($price->setup_fee > 0)<span>{{ __('+ :fee setup', ['fee' => money($price->setup_fee, $currency)]) }}</span>@endif
                        </label>
                    @endforeach
                </div>
                @error('billing_cycle')<p class="error" style="color:var(--nb-crit);font-size:.85rem;margin:0">{{ $message }}</p>@enderror
            </fieldset>

            @include('theme::store.partials.resources', ['resources' => $resources ?? []])

            @include('theme::store.partials.order-fields', ['orderFields' => $orderFields ?? []])

            @if ($product->requires_domain)
                <x-input name="domain" :label="__('Your domain name')" placeholder="example.com" :help="__('The website address this hosting is for. You can use a domain you already own.')" required autocomplete="off" />
                @if ($sellsDomains)
                    <x-checkbox name="register_domain" :label="__('Also register this domain for me')" :checked="(bool) old('register_domain')" />
                @endif
            @endif

            @if ($addons->isNotEmpty())
                <fieldset style="border:0;padding:0;margin:0;display:grid;gap:.6rem">
                    <legend class="label" style="margin-bottom:.5rem">{{ __('Add-ons') }} <span class="muted" style="font-weight:400">{{ __('optional') }}</span></legend>
                    <div class="addon-options">
                        @foreach ($addons as $addon)
                            @php $addonPrices = $addon->prices->where('currency', $currency)->mapWithKeys(fn ($price) => [$price->billing_cycle->value => money($price->price, $currency).$price->billing_cycle->suffix()]); @endphp
                            <label class="addon-option" x-show="@js($addonPrices->keys()->all()).includes(cycle)">
                                <input type="checkbox" name="addons[]" value="{{ $addon->id }}" @checked(in_array($addon->id, (array) old('addons', [])))>
                                <span><b>{{ $addon->name }}</b>@if ($addon->is_popular) <x-pill tone="good">{{ __('Popular') }}</x-pill>@endif @if ($addon->description)<br><span class="muted" style="font-size:.85rem">{{ $addon->description }}</span>@endif</span>
                                <span class="price" x-text="@js($addonPrices->all())[cycle] ?? ''"></span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif

            @error('product_id')<div class="flash" data-tone="crit">{{ $message }}</div>@enderror
        </form>

        <div class="order-side">
            <section class="card summary" aria-label="{{ __('Order summary') }}">
                <h2 style="font-size:1.05rem">{{ __('Order summary') }}</h2>
                @if ($canOrder)
                    @foreach ($quote['lines'] ?? [] as $line)
                        <div class="summary-row" x-show="false"><span>{{ $line['title'] }}<br><span class="muted summary-note">{{ $line['summary'] }}</span></span><span class="num">{{ $line['amount'] }}</span></div>
                    @endforeach
                    <template x-for="(line, index) in (quote ? quote.lines : [])" :key="index">
                        <div class="summary-row">
                            <span><bdi x-text="line.title"></bdi><br><span class="muted summary-note" x-text="line.summary"></span><template x-for="extra in extrasOf(line)" :key="extra"><span class="muted summary-note summary-extra">+ <bdi x-text="extra"></bdi></span></template></span>
                            <span class="num" x-text="line.amount"></span>
                        </div>
                    </template>
                    <div class="summary-row" style="color:var(--nb-good)" x-show="quote && quote.discount > 0" @if (($quote['discount'] ?? 0) <= 0) x-cloak @endif>
                        <span>{{ __('You save') }}</span><span class="num" x-text="quote ? '-' + quote.discount_label : ''">{{ ($quote['discount'] ?? 0) > 0 ? '-'.$quote['discount_label'] : '' }}</span>
                    </div>
                    <div class="summary-row" x-show="quote && quote.tax" @if (! ($quote['tax'] ?? null)) x-cloak @endif>
                        <span x-text="quote?.tax?.label">{{ $quote['tax']['label'] ?? '' }}</span><span class="num" x-text="quote?.tax?.amount">{{ $quote['tax']['amount'] ?? '' }}</span>
                    </div>
                    <div class="summary-row total" aria-live="polite" x-bind:data-loading="loading">
                        <span>{{ __('Total due today') }}</span><span class="num" x-text="total()">{{ $quote['total_label'] ?? '—' }}</span>
                    </div>
                    @foreach ($quote['renewals'] ?? [] as $renewal)
                        <p class="muted summary-note" style="margin:0" x-show="false"><bdi>{{ $renewal }}</bdi></p>
                    @endforeach
                    <template x-for="renewal in (quote ? quote.renewals : [])" :key="renewal">
                        <p class="muted summary-note" style="margin:0"><bdi x-text="renewal"></bdi></p>
                    </template>
                    <p class="error" style="margin:0" role="alert" x-show="problem" x-text="problem" x-cloak></p>
                @endif
                <button class="btn btn-primary btn-block" type="submit" form="order-form" @disabled(! $canOrder)><x-icon name="cart" />{{ __('Add to cart') }}</button>
            </section>

            <aside class="card" style="display:grid;gap:.8rem">
                <h2 style="font-size:1.05rem">{{ __('What you get') }}</h2>
                @if ($features->isNotEmpty())
                    <ul class="features">
                        @foreach ($features as $feature)
                            <li><bdi>{{ $feature }}</bdi></li>
                        @endforeach
                    </ul>
                @else
                    <p class="muted" style="margin:0">{{ $product->type->label() }}</p>
                @endif
                <p class="muted" style="margin:0;font-size:.85rem">{{ __('Set up automatically after payment. Cancel any time.') }}</p>
            </aside>
        </div>

        @if ($canOrder)
            {{-- On phones the summary is under the form, so the total stays in view here. --}}
            <div class="order-bar">
                <span><small>{{ __('Total due today') }}</small><b class="num" x-text="total()">{{ $quote['total_label'] ?? '—' }}</b></span>
                <button class="btn btn-primary" type="submit" form="order-form"><x-icon name="cart" />{{ __('Add to cart') }}</button>
            </div>
        @endif
    </div>
@endsection
