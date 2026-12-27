{{-- The files of one ticket message. "route" is the download route of the area the page is in. --}}
@props(['reply', 'route'])
@if ($reply->attachments->isNotEmpty())
    <ul class="ticket-files" aria-label="{{ __('Attached files') }}">
        @foreach ($reply->attachments as $file)
            <li><a href="{{ route($route, [$reply->ticket, $file]) }}" @if ($file->isPicture()) target="_blank" rel="noopener" @endif><x-icon :name="$file->isPicture() ? 'eye' : 'paperclip'" /><bdi>{{ $file->name }}</bdi><span class="muted">{{ $file->sizeLabel() }}</span></a></li>
        @endforeach
    </ul>
@endif
