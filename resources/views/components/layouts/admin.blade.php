@props(['title'])
@php
    $admin = auth('admin')->user();
    $can = fn (string $permission): bool => $admin->hasPermission($permission);
    $nav = array_filter([
        ['route' => 'admin.dashboard', 'match' => 'admin.dashboard', 'icon' => 'home', 'label' => __('Dashboard'), 'show' => true],
        ['route' => 'admin.clients.index', 'match' => 'admin.clients.*', 'icon' => 'users', 'label' => __('Clients'), 'show' => $can('clients.view')],
        ['route' => 'admin.orders.index', 'match' => 'admin.orders.*', 'icon' => 'cart', 'label' => __('Orders'), 'show' => $can('orders.manage'), 'count' => $pendingOrders],
        ['route' => 'admin.services.index', 'match' => ['admin.services.*', 'admin.cancellations.*'], 'icon' => 'box', 'label' => __('Services'), 'show' => $can('services.manage')],
        ['route' => 'admin.domains.index', 'match' => 'admin.domains.*', 'icon' => 'globe', 'label' => __('Domains'), 'show' => $can('domains.manage')],
        ['route' => 'admin.invoices.index', 'match' => ['admin.invoices.*', 'admin.credit-notes.*', 'admin.exports.*'], 'icon' => 'receipt', 'label' => __('Invoices'), 'show' => $can('billing.view')],
        ['route' => 'admin.quotes.index', 'match' => 'admin.quotes.*', 'icon' => 'layers', 'label' => __('Quotes'), 'show' => $can('billing.view')],
        ['route' => $can('support.manage') ? 'admin.tickets.index' : ($can('content.manage') ? 'admin.kb.index' : 'admin.network.index'), 'match' => ['admin.tickets.*', 'admin.kb.*', 'admin.announcements.*', 'admin.network.*'], 'icon' => 'ticket', 'label' => __('Support'), 'show' => $can('support.manage') || $can('content.manage') || $can('status.manage'), 'count' => $can('support.manage') ? $ticketsAwaitingReply : null],
    ], fn (array $item): bool => $item['show']);
    $setup = array_filter([
        ['route' => 'admin.products.index', 'match' => ['admin.products.*', 'admin.product-groups.*', 'admin.product-addons.*'], 'icon' => 'store', 'label' => __('Products'), 'show' => $can('products.manage')],
        ['route' => 'admin.coupons.index', 'match' => 'admin.coupons.*', 'icon' => 'tag', 'label' => __('Coupons'), 'show' => $can('coupons.manage')],
        ['route' => 'admin.affiliates.index', 'match' => 'admin.affiliates.*', 'icon' => 'star', 'label' => __('Affiliates'), 'show' => $can('affiliates.manage')],
        ['route' => 'admin.servers.index', 'match' => 'admin.servers.*', 'icon' => 'server', 'label' => __('Servers'), 'show' => $can('products.manage')],
        ['route' => 'admin.machines.index', 'match' => 'admin.machines.*', 'icon' => 'power', 'label' => __('Hardware'), 'show' => $can('hardware.power')],
        ['route' => 'admin.automations.index', 'match' => 'admin.automations.*', 'icon' => 'zap', 'label' => __('Automations'), 'show' => $can('automations.manage')],
        ['route' => 'admin.extensions.index', 'match' => ['admin.extensions.*', 'admin.settings.gateways.*', 'admin.settings.registrars.*', 'admin.marketplace.settings', 'admin.addons.*'], 'icon' => 'plug', 'label' => __('Extensions'), 'show' => $can('settings.manage') || $can('products.manage') || $can('marketplace.manage'), 'count' => $extensionsNeedSettings ?: null, 'pages' => $can('marketplace.manage') ? $addonPages : []],
        ['route' => 'admin.marketplace.index', 'match' => 'admin.marketplace.*', 'except' => 'admin.marketplace.settings', 'icon' => 'puzzle', 'label' => __('Marketplace'), 'show' => $can('marketplace.manage'), 'count' => $marketplaceUpdates ?: null],
        ['route' => 'admin.health.index', 'match' => 'admin.health.*', 'icon' => 'shield', 'label' => __('Site health'), 'show' => $can('security.manage'), 'count' => $healthUrgent ?: null],
        ['route' => 'admin.settings.index', 'match' => ['admin.settings.*'], 'except' => ['admin.settings.gateways.*', 'admin.settings.registrars.*'], 'icon' => 'settings', 'label' => __('Settings'), 'show' => $can('settings.manage') || $can('staff.manage')],
        ['route' => 'admin.updates.index', 'match' => 'admin.updates.*', 'icon' => 'refresh', 'label' => __('Updates'), 'show' => $can('system.update'), 'count' => $updateAvailable ? 1 : null],
    ], fn (array $item): bool => $item['show']);
    $storeNav = config('nuvabill.marketplace.store') && $can('marketplace.review') ? [
        ['route' => 'admin.store.reviews.index', 'match' => 'admin.store.reviews.*', 'icon' => 'shield', 'label' => __('Review queue'), 'count' => \App\Models\MarketplaceVersion::query()->where('status', \App\Models\MarketplaceVersion::STATUS_PENDING)->count() ?: null],
        ['route' => 'admin.store.items.index', 'match' => 'admin.store.items.*', 'icon' => 'package', 'label' => __('Items')],
        ['route' => 'admin.store.developers.index', 'match' => 'admin.store.developers.*', 'icon' => 'code', 'label' => __('Developers')],
        ['route' => 'admin.store.licenses.index', 'match' => 'admin.store.licenses.*', 'icon' => 'key', 'label' => __('Licenses')],
        ['route' => 'admin.store.sites.index', 'match' => 'admin.store.sites.*', 'icon' => 'server', 'label' => __('Connected sites'), 'count' => \App\Models\MarketplaceSite::query()->where('status', \App\Models\MarketplaceSite::STATUS_PENDING)->count() ?: null],
        ['route' => 'admin.store.payouts.index', 'match' => 'admin.store.payouts.*', 'icon' => 'card', 'label' => __('Payouts')],
    ] : [];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::direction() }}">
<head>
    <title>{{ $title }} · {{ setting('company.name') }}</title>
    @include('partials.head', ['assets' => ['resources/css/admin.css', 'resources/js/app.js']])
    @include('admin.phone.head')
    <x-extension-head area="admin" />
</head>
<body data-admin-app="{{ route('admin.service-worker') }}" data-admin-scope="{{ \App\Http\Controllers\Admin\PhoneAppController::scope() }}">
<div class="admin-shell" x-data="{ menu: false }" @keydown.escape.window="menu = false">
    <div class="side-overlay" x-show="menu" x-cloak @click="menu = false"></div>

    <aside class="admin-side" :class="{ 'is-open': menu }" aria-label="{{ __('Admin navigation') }}">
        <a class="admin-brand" href="{{ route('admin.dashboard') }}"><x-logo /><span>{{ \App\Support\BrandIcon::inUse() ? setting('company.name') : \App\Support\Branding::PRODUCT_NAME }}</span></a>

        @foreach ($nav as $item)
            <a class="nav-link" href="{{ route($item['route']) }}" @if (request()->routeIs($item['match'])) aria-current="page" @endif>
                <x-icon :name="$item['icon']" />{{ $item['label'] }}
                @if (! empty($item['count']))<span class="count">{{ $item['count'] }}</span>@endif
            </a>
        @endforeach

        @php $serverModulePages ??= []; @endphp
        @if ($setup || $serverModulePages)
            <div class="nav-label">{{ __('Setup') }}</div>
            @foreach ($setup as $item)
                @php $current = request()->routeIs($item['match']) && ! request()->routeIs($item['except'] ?? []); @endphp
                <a class="nav-link" href="{{ route($item['route']) }}" @if ($current) aria-current="page" @endif>
                    <x-icon :name="$item['icon']" />{{ $item['label'] }}
                    @if (! empty($item['count']) && $item['route'] === 'admin.extensions.index')<span class="count" data-tone="warn" title="{{ __('Switched on, but not working yet') }}">{{ $item['count'] }}</span>@elseif (! empty($item['count']))<span class="count">{{ $item['count'] }}</span>@endif
                </a>
                @foreach ($item['pages'] ?? [] as $pageName => $pageUrl)
                    <a class="nav-link nav-sub" href="{{ $pageUrl }}" @if (request()->url() === $pageUrl) aria-current="page" @endif>{{ $pageName }}</a>
                @endforeach
            @endforeach
            {{-- Admin pages of server modules, for staff with each module's own permission. --}}
            @foreach ($serverModulePages as $pageName => $pageUrl)
                <a class="nav-link" href="{{ $pageUrl }}" @if (str_starts_with(request()->url().'/', $pageUrl.'/')) aria-current="page" @endif><x-icon name="server" />{{ $pageName }}</a>
            @endforeach
        @endif

        @if ($storeNav)
            <div class="nav-label">{{ __('Marketplace store') }}</div>
            @foreach ($storeNav as $item)
                <a class="nav-link" href="{{ route($item['route']) }}" @if (request()->routeIs($item['match'])) aria-current="page" @endif>
                    <x-icon :name="$item['icon']" />{{ $item['label'] }}
                    @if (! empty($item['count']))<span class="count">{{ $item['count'] }}</span>@endif
                </a>
            @endforeach
        @endif

        <div class="side-foot">
            <a href="{{ route('admin.profile.edit') }}" class="avatar" title="{{ __('Your profile') }}">{{ $admin->initials() }}</a>
            <div style="min-width:0;flex:1">
                <a href="{{ route('admin.profile.edit') }}" class="row-link" style="display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{{ $admin->name }}</a>
                <span class="faint" style="font-size:.76rem">{{ $admin->role?->name }}</span>
            </div>
            <form method="POST" action="{{ route('admin.logout') }}">
                @csrf
                <button class="icon-btn" type="submit" title="{{ __('Sign out') }}" aria-label="{{ __('Sign out') }}"><x-icon name="logout" /></button>
            </form>
        </div>
    </aside>

    <div class="admin-main">
        <x-demo-banner />
        <header class="admin-topbar">
            <button class="icon-btn mobile-only" type="button" @click="menu = true" aria-label="{{ __('Open menu') }}"><x-icon name="menu" /></button>
            @if ($can('clients.view'))
                <form class="search-box" method="GET" action="{{ route('admin.clients.index') }}" role="search">
                    <x-icon name="search" />
                    <input class="input" type="search" name="q" value="{{ request()->routeIs('admin.clients.index') ? request('q') : '' }}" placeholder="{{ __('Search clients by name, email or ID') }}" aria-label="{{ __('Search clients') }}">
                </form>
            @endif
            <span style="flex:1"></span>
            @php
                $quickNew = array_filter([
                    $can('clients.manage') ? ['url' => route('admin.clients.create'), 'icon' => 'user', 'label' => __('New client')] : null,
                    $can('billing.manage') ? ['url' => route('admin.invoices.create'), 'icon' => 'receipt', 'label' => __('New invoice')] : null,
                    $can('products.manage') ? ['url' => route('admin.products.create'), 'icon' => 'box', 'label' => __('New product')] : null,
                ]);
            @endphp
            @if ($quickNew)
                <div class="quick-new" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
                    <button class="btn btn-primary btn-sm" type="button" @click="open = ! open" :aria-expanded="open" aria-haspopup="true"><x-icon name="plus" />{{ __('New') }}<x-icon name="chevron-down" /></button>
                    <div class="dropdown" x-show="open" x-cloak>
                        @foreach ($quickNew as $item)
                            <a href="{{ $item['url'] }}"><x-icon :name="$item['icon']" />{{ $item['label'] }}</a>
                        @endforeach
                    </div>
                </div>
            @endif
            <a class="btn btn-sm" href="{{ route('store.index') }}" target="_blank" rel="noopener" aria-label="{{ __('View store') }}"><x-icon name="external" /><span class="topbar-label">{{ __('View store') }}</span></a>
            <x-language-switcher :action="route('admin.language')" :locales="collect(\App\Support\Locales::ALL)->map(fn (array $locale): string => $locale['native'])->all()" class="btn btn-sm" />
            <button class="icon-btn" type="button" onclick="nuvabillToggleTheme()" aria-label="{{ __('Switch light or dark mode') }}"><x-icon name="moon" /></button>
        </header>

        <main class="admin-content" id="main">
            @foreach ($licenseWarnings as $warning)
                <div class="flash" data-tone="warn" role="alert">
                    <span><b>{{ __(':name is unlicensed.', ['name' => $warning['name']]) }}</b> {{ $warning['message'] }}</span>
                    @if ($can('marketplace.manage'))<a class="btn btn-sm" href="{{ route('admin.marketplace.show', $warning['slug']) }}">{{ __('Fix it') }}</a>@endif
                </div>
            @endforeach
            <x-flash />
            {{ $slot }}
        </main>
    </div>

    @php
        // The phone app's tab bar: the four places staff use most, then everything else under More.
        $tabs = array_slice(array_values(array_filter([
            ['route' => 'admin.today', 'match' => 'admin.today', 'icon' => 'home', 'label' => __('Today'), 'show' => true],
            ['route' => $can('support.manage') ? 'admin.tickets.index' : ($can('content.manage') ? 'admin.kb.index' : 'admin.network.index'), 'match' => ['admin.tickets.*', 'admin.kb.*', 'admin.announcements.*', 'admin.network.*'], 'icon' => 'ticket', 'label' => __('Support'), 'show' => $can('support.manage') || $can('content.manage') || $can('status.manage'), 'count' => $can('support.manage') ? $ticketsAwaitingReply : null],
            ['route' => 'admin.orders.index', 'match' => 'admin.orders.*', 'icon' => 'cart', 'label' => __('Orders'), 'show' => $can('orders.manage'), 'count' => $pendingOrders],
            ['route' => 'admin.clients.index', 'match' => 'admin.clients.*', 'icon' => 'users', 'label' => __('Clients'), 'show' => $can('clients.view')],
            ['route' => 'admin.invoices.index', 'match' => ['admin.invoices.*', 'admin.credit-notes.*', 'admin.exports.*'], 'icon' => 'receipt', 'label' => __('Invoices'), 'show' => $can('billing.view')],
        ], fn (array $tab): bool => $tab['show'])), 0, 4);
    @endphp
    <nav class="tabbar" aria-label="{{ __('Quick navigation') }}">
        @foreach ($tabs as $tab)
            <a href="{{ route($tab['route']) }}" @if (request()->routeIs($tab['match'])) aria-current="page" @endif><span class="tab-icon"><x-icon :name="$tab['icon']" />@if (! empty($tab['count']))<span class="tab-count">{{ $tab['count'] }}</span>@endif</span>{{ $tab['label'] }}</a>
        @endforeach
        <a href="#" @click.prevent="menu = true"><span class="tab-icon"><x-icon name="menu" /></span>{{ __('More') }}</a>
    </nav>
</div>
</body>
</html>
