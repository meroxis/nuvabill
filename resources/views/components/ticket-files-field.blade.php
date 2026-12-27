{{-- The "Attach files" field of a ticket form. The form needs enctype="multipart/form-data". --}}
@php
    use App\Tickets\Attachments;

    $size = \Illuminate\Support\Number::fileSize(Attachments::maxUploadBytes());
    $problems = collect($errors->get('files'))->merge(collect($errors->get('files.*'))->flatten())->unique();
    // PHP turns away a whole form above this size. A little is left for the text.
    $total = max(0, ini_parse_quantity((string) ini_get('post_max_size')) - 100 * 1024);
@endphp
@if (Attachments::enabled())
    <div {{ $attributes->class('field') }}>
        <label for="f-files">{{ __('Attach files') }}</label>
        <input id="f-files" class="input" type="file" name="files[]" multiple accept="{{ Attachments::accept() }}"
            data-max-files="{{ Attachments::MAX_FILES }}" data-max-bytes="{{ Attachments::maxUploadBytes() }}" data-max-total="{{ $total }}"
            data-too-many="{{ __('Attach up to :count files.', ['count' => Attachments::MAX_FILES]) }}"
            data-too-large="{{ __('These files are too large. A file can be up to :size.', ['size' => $size]) }}"
            aria-describedby="f-files-help" @if ($problems->isNotEmpty()) aria-invalid="true" @endif>
        @foreach ($problems as $problem)
            <p class="error">{{ $problem }}</p>
        @endforeach
        <p class="help" id="f-files-help">{{ __('Up to :count files of :size each: pictures, PDF, text, ZIP or office files.', ['count' => Attachments::MAX_FILES, 'size' => $size]) }}</p>
    </div>
@endif
