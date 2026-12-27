<x-layouts.admin :title="__('Ticket email and files')">
    <x-settings-page>
        <div class="grid-halves" style="align-items:start">
            <section class="card" style="display:grid;gap:1rem;min-width:0">
                <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap">
                    <h2 style="font-size:1.05rem">{{ __('Tickets by email') }}</h2>
                    @if (! $on)
                        <span class="pill">{{ __('Not set up') }}</span>
                    @elseif ($status['error'] !== null)
                        <span class="pill" data-tone="crit">{{ __('Not working') }}</span>
                    @else
                        <span class="pill" data-tone="good">{{ __('Connected') }}</span>
                    @endif
                </div>
                <p class="muted" style="margin:0;font-size:.9rem">{{ __('Clients open a ticket by writing to your support address, and answer by replying to a ticket email. Connect a mailbox that is only used for support.') }}</p>

                @if ($on && $status['error'] !== null)
                    <p class="flash" data-tone="crit" style="margin:0" role="alert">{{ __('Could not open the mailbox: :error', ['error' => $status['error']]) }}</p>
                @endif

                <form method="POST" action="{{ route('admin.settings.tickets.mailbox') }}" id="mailbox" class="form-grid">
                    @csrf
                    @method('PUT')
                    <x-input name="address" type="email" :label="__('Support address')" :value="setting('tickets.mail_address')" placeholder="support@example.com" :help="__('Where clients write to. Answers to ticket emails come here too.')" required class="span-2" />
                    <x-input name="host" :label="__('IMAP server')" :value="setting('tickets.mail_host')" placeholder="mail.example.com" required />
                    <x-input name="port" type="number" min="1" max="65535" :label="__('Port')" :value="setting('tickets.mail_port')" required />
                    <x-input name="username" :label="__('Username')" :value="setting('tickets.mail_username')" placeholder="support@example.com" autocomplete="off" required />
                    <x-input name="password" type="password" :label="__('Password')" :help="$on ? __('Saved. Leave empty to keep it.') : null" autocomplete="new-password" />
                    <x-select name="encryption" :label="__('Encryption')" :options="['ssl' => 'SSL/TLS (port 993)', 'starttls' => 'STARTTLS (port 143)']" :value="setting('tickets.mail_encryption')" required />
                    <x-select name="department" :label="__('New tickets go to')" :options="$departments" :value="setting('tickets.mail_department') ?? array_key_first($departments)" required />
                </form>

                <div class="form-actions">
                    <button class="btn btn-primary" type="submit" form="mailbox">{{ $on ? __('Save') : __('Connect mailbox') }}</button>
                    @if ($on)
                        <form method="POST" action="{{ route('admin.settings.tickets.mailbox.check') }}">@csrf<button class="btn" type="submit">{{ __('Check now') }}</button></form>
                        <form method="POST" action="{{ route('admin.settings.tickets.mailbox.disconnect') }}">@csrf @method('DELETE')<button class="btn btn-ghost" type="submit">{{ __('Disconnect') }}</button></form>
                    @endif
                </div>
                <p class="muted" style="margin:0;font-size:.85rem">{{ __('Emails already in the mailbox are left alone. Only clients can open tickets by email, and Nuvabill checks that an email really comes from the client before it counts.') }}</p>
            </section>

            <form method="POST" action="{{ route('admin.settings.tickets.files') }}" class="card" style="display:grid;gap:1rem;min-width:0">
                @csrf
                @method('PUT')
                <h2 style="font-size:1.05rem">{{ __('Files on tickets') }}</h2>
                <x-checkbox name="attachments" :label="__('Clients and staff can attach files')" :checked="setting('tickets.attachments')" :help="__('Pictures, PDF, text, ZIP and office files. Only the client and your support staff can open them.')" />
                <x-input name="attachment_mb" type="number" min="1" max="50" :label="__('Largest file in MB')" :value="setting('tickets.attachment_mb')" required
                    :help="__('PHP on this server takes files up to :size.', ['size' => \Illuminate\Support\Number::fileSize(\Illuminate\Http\UploadedFile::getMaxFilesize())])" />
                <div><button class="btn btn-primary" type="submit">{{ __('Save') }}</button></div>
            </form>
        </div>

        @if ($emails->isNotEmpty())
            <section class="card card-flush">
                <div class="card-header"><h2>{{ __('Latest emails') }}</h2>@if ($status['checked_at'])<span class="faint" style="font-size:.85rem">{{ __('Checked :time', ['time' => \Illuminate\Support\Carbon::createFromTimestamp($status['checked_at'])->diffForHumans()]) }}</span>@endif</div>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>{{ __('From') }}</th><th>{{ __('Subject') }}</th><th>{{ __('Result') }}</th><th>{{ __('Date') }}</th></tr></thead>
                    <tbody>
                        @foreach ($emails as $email)
                            <tr>
                                <td>{{ $email->from_address ?? '–' }}</td>
                                <td dir="auto">{{ $email->subject ?: '–' }}</td>
                                <td>{{ $email->resultLabel() }}@if ($email->ticket) · @if (auth('admin')->user()->hasPermission('support.manage'))<a href="{{ route('admin.tickets.show', $email->ticket) }}">#{{ $email->ticket->number }}</a>@else#{{ $email->ticket->number }}@endif @endif</td>
                                <td style="white-space:nowrap">{{ $email->created_at->translatedFormat('d M H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            </section>
        @endif
    </x-settings-page>
</x-layouts.admin>
