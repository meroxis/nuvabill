<x-layouts.admin :title="__('Saved replies')">
    <div class="page-head">
        <div>
            <h1>{{ __('Saved replies') }}</h1>
            <p>{{ __('Answers you write once. Insert one into a ticket reply, then change it before you send.') }}</p>
        </div>
    </div>

    @include('admin.support.nav')

    <div class="grid-2" style="--grid-2-columns:minmax(0,2fr) minmax(0,1fr);align-items:start">
        <div style="display:grid;gap:14px;min-width:0">
            @if ($replies->isEmpty())
                <section class="card"><div class="empty"><strong>{{ __('No saved replies yet') }}</strong>{{ __('Add the answers you send most often, such as how to point a domain to your nameservers.') }}</div></section>
            @endif

            @foreach ($replies as $reply)
                <section class="card" style="display:grid;gap:.8rem">
                    <form method="POST" action="{{ route('admin.saved-replies.update', $reply) }}" style="display:grid;gap:.8rem">
                        @csrf
                        @method('PUT')
                        <x-input name="title" :label="__('Title')" :value="$reply->title" :id="'r-title-'.$reply->id" maxlength="100" required />
                        <x-textarea name="body" :label="__('Text')" :value="$reply->body" :id="'r-body-'.$reply->id" rows="5" maxlength="20000" required :refill="false" />
                        <div class="form-actions">
                            <button class="btn" type="submit">{{ __('Save') }}</button>
                            <button class="btn btn-ghost" type="submit" form="r-delete-{{ $reply->id }}">{{ __('Delete') }}</button>
                        </div>
                    </form>
                    <form method="POST" action="{{ route('admin.saved-replies.destroy', $reply) }}" id="r-delete-{{ $reply->id }}">
                        @csrf
                        @method('DELETE')
                    </form>
                </section>
            @endforeach
        </div>

        <aside style="display:grid;gap:14px;min-width:0">
            <form method="POST" action="{{ route('admin.saved-replies.store') }}" class="card" style="display:grid;gap:.8rem">
                @csrf
                <h2 style="font-size:1.05rem">{{ __('New saved reply') }}</h2>
                <x-input name="title" :label="__('Title')" id="r-new-title" maxlength="100" required :placeholder="__('For example Nameservers')" />
                <x-textarea name="body" :label="__('Text')" id="r-new-body" rows="7" maxlength="20000" required />
                <div><button class="btn btn-primary" type="submit"><x-icon name="plus" />{{ __('Add') }}</button></div>
            </form>

            <section class="card" style="display:grid;gap:.5rem">
                <h2 style="font-size:1.05rem">{{ __('Placeholders') }}</h2>
                <p class="muted" style="margin:0;font-size:.88rem">{{ __('These are filled in for the ticket when you insert the reply.') }}</p>
                <ul class="list-plain" style="gap:4px">
                    @foreach ($placeholders as $placeholder)
                        <li><code class="mono">{{ $placeholder }}</code></li>
                    @endforeach
                </ul>
            </section>
        </aside>
    </div>
</x-layouts.admin>
