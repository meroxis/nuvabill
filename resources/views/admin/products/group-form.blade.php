@php $editing = $group->exists; @endphp
<x-layouts.admin :title="$editing ? __('Edit group') : __('New group')">
    <div class="page-head"><div><h1>{{ $editing ? __('Edit group') : __('New product group') }}</h1></div></div>

    <form method="POST" action="{{ $editing ? route('admin.product-groups.update', $group) : route('admin.product-groups.store') }}" class="card" style="display:grid;gap:1.1rem;max-width:960px">
        @csrf
        @if ($editing) @method('PUT') @endif
        <div class="form-grid">
            <x-input name="name" :label="__('Name')" :value="$group->name" required :help="__('For example “Web hosting”.')" />
            <x-input name="slug" :label="__('Web address')" :value="$group->slug" :help="__('Used in the store link. Leave empty to create it from the name.')" />
            <x-textarea name="description" :label="__('Description')" :value="$group->description" rows="3" class="span-2" />
            <x-input name="sort_order" type="number" min="0" :label="__('Sort order')" :value="$group->sort_order ?? 0" />
            {{-- The marketplace store sells its items from their own pages, out of a hidden group. --}}
            <x-checkbox name="is_visible" :label="__('Show in the store')" :checked="$group->is_visible"
                :help="config('nuvabill.marketplace.store') && $group->slug === \App\Marketplace\Store\ItemPublisher::PRODUCT_GROUP ? null : __('When off, the group and its products are not in the store and cannot be ordered.')" />
        </div>
        <x-content-languages :model="$group" :body-limit="2000" />
        <div class="card-header" style="margin:0"><h2>{{ __('Search appearance') }}</h2></div>
        <x-search-appearance :title="$group->seo_title" :description="$group->seo_description" :default-title="$group->exists ? \App\Seo\SeoText::withPattern($group->name) : ''"
            :default-description="$group->exists ? \App\Seo\SeoText::limit(\App\Seo\SeoText::plain($group->description), \App\Seo\Seo::DESCRIPTION_LIMIT) : ''"
            :url="\App\Seo\SiteAddress::url('store/'.$group->slug)" :hidden="(bool) $group->seo_hidden" />
        <x-seo-languages :values="$seoTranslations['values']" :ready="$seoTranslations['ready']"
            :main-title="$seoTranslations['mainTitle']" :main-description="$seoTranslations['mainDescription']" />
        <div class="form-actions">
            <button class="btn btn-primary" type="submit">{{ __('Save group') }}</button>
            <a class="btn" href="{{ route('admin.products.index') }}">{{ __('Cancel') }}</a>
        </div>
    </form>

    @if ($editing)
        <form method="POST" action="{{ route('admin.product-groups.destroy', $group) }}" data-confirm="{{ __('Delete this group?') }}">
            @csrf
            @method('DELETE')
            <button class="btn btn-danger btn-sm" type="submit">{{ __('Delete group') }}</button>
        </form>
    @endif
</x-layouts.admin>
