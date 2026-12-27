@props(['model', 'bodyLimit' => 5000, 'help' => null])
{{--
    Name and description of a product, store group or add-on in the site's other languages.
    Posted as content_translations[{code}][title] and [body]; saved by App\Support\ContentLanguages.
--}}
@php
    $languages = \App\Support\ContentLanguages::others();
    $rows = $model->exists && $languages !== [] ? $model->translations()->get()->keyBy('locale') : collect();
    $filled = $rows->only(array_keys($languages))->filter(fn ($row): bool => filled($row->title) || filled($row->body))->count();
    $hasErrors = collect($errors->keys())->contains(fn (string $key): bool => str_starts_with($key, 'content_translations'));
    $text = fn (string $key, ?string $saved): string => is_string($value = old($key, $saved ?? '')) ? $value : '';
@endphp
@if ($languages !== [])
    <details style="border:1px solid var(--nb-line);border-radius:6px;padding:.7rem .9rem" @if ($hasErrors) open @endif>
        <summary style="cursor:pointer">
            <span class="label">{{ __('Name and description in other languages') }}</span>
            <span class="muted" style="margin-inline-start:.4rem">{{ __(':count of :total written', ['count' => $filled, 'total' => count($languages)]) }}</span>
        </summary>
        <p class="help" style="margin:.6rem 0 0">{{ __('Clients see these in the store and in their account. Empty fields show the main text. Invoices keep the main name.') }}</p>
        @error('content_translations')<p class="error">{{ $message }}</p>@enderror

        @foreach (array_keys($languages) as $code)
            @php
                $lang = \App\Support\Locales::htmlLang($code);
                $dir = \App\Support\Locales::isRtl($code) ? 'rtl' : 'ltr';
                $titleKey = 'content_translations.'.$code.'.title';
                $bodyKey = 'content_translations.'.$code.'.body';
                $id = 'f-content-'.\Illuminate\Support\Str::slug($code);
            @endphp
            <div role="group" aria-labelledby="{{ $id }}-name" style="display:grid;gap:.6rem;padding-top:.9rem;margin-top:.9rem;border-top:1px solid var(--nb-line)">
                <strong id="{{ $id }}-name">{{ \App\Support\Locales::displayName($code) }}</strong>
                <div class="field">
                    <label for="{{ $id }}-title">{{ __('Name') }}</label>
                    <input id="{{ $id }}-title" class="input" type="text" name="content_translations[{{ $code }}][title]" maxlength="120"
                        lang="{{ $lang }}" dir="{{ $dir }}" value="{{ $text($titleKey, $rows->get($code)?->title) }}" placeholder="{{ $model->name }}" @error($titleKey) aria-invalid="true" @enderror>
                    @error($titleKey)<p class="error">{{ $message }}</p>@enderror
                </div>
                <div class="field">
                    <label for="{{ $id }}-body">{{ __('Description') }}</label>
                    <textarea id="{{ $id }}-body" class="textarea" name="content_translations[{{ $code }}][body]" rows="3" maxlength="{{ $bodyLimit }}"
                        lang="{{ $lang }}" dir="{{ $dir }}" placeholder="{{ $model->description }}" @error($bodyKey) aria-invalid="true" @enderror>{{ $text($bodyKey, $rows->get($code)?->body) }}</textarea>
                    @if ($help)<p class="help">{{ $help }}</p>@endif
                    @error($bodyKey)<p class="error">{{ $message }}</p>@enderror
                </div>
            </div>
        @endforeach
    </details>
@endif
