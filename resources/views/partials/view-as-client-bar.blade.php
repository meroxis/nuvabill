{{-- Shown to staff on every page while they view the client area as a client. Its styles are its own, so it looks the same in every theme. --}}
<div style="height:76px" aria-hidden="true"></div>
<div id="view-as-client" role="status" dir="{{ \App\Support\Locales::direction() }}" style="position:fixed;inset:auto 0 0 0;z-index:2147483000;display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;justify-content:center;padding:10px 16px;background:#7a2e0b;color:#fff;font:500 14px/1.4 system-ui,sans-serif;box-shadow:0 -2px 12px rgba(0,0,0,.25)">
    <span>{{ __('You are viewing the client area as :name. You can look, but not change anything.', ['name' => $client->name]) }}</span>
    <form method="POST" action="{{ route('admin.clients.view-as.stop') }}" style="margin:0">
        @csrf
        <button type="submit" style="padding:6px 14px;border:0;border-radius:6px;background:#fff;color:#7a2e0b;font:600 14px/1.4 system-ui,sans-serif;cursor:pointer">{{ __('Back to admin') }}</button>
    </form>
</div>
