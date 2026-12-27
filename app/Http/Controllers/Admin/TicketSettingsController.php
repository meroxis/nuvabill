<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TicketDepartment;
use App\Models\TicketEmail;
use App\Support\Activity;
use App\Support\Settings;
use App\Tickets\Mailbox;
use App\Tickets\MailIntake;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Settings → Ticket email and files: the mailbox clients write to, and files on tickets.
 */
class TicketSettingsController extends Controller
{
    public function edit(): View
    {
        return view('admin.settings.tickets', [
            'on' => Mailbox::isOn(),
            'status' => MailIntake::status(),
            'departments' => TicketDepartment::query()->orderBy('sort_order')->orderBy('id')->pluck('name', 'id')->all(),
            'emails' => TicketEmail::query()->with('ticket')->latest('id')->limit(20)->get(),
        ]);
    }

    public function files(Request $request, Settings $settings): RedirectResponse
    {
        $data = $request->validate([
            'attachments' => ['boolean'],
            'attachment_mb' => ['required', 'integer', 'between:1,50'],
        ]);

        $settings->setMany(['tickets.attachments' => $request->boolean('attachments'), 'tickets.attachment_mb' => (int) $data['attachment_mb']]);
        Activity::log('settings.tickets', 'Ticket file settings changed');

        return back()->with('status', __('Settings saved.'));
    }

    /**
     * Connect the mailbox. It is only saved when signing in works.
     */
    public function mailbox(Request $request, Settings $settings, Mailbox $mailbox): RedirectResponse
    {
        $data = $request->validate([
            'address' => ['required', 'email', 'max:190'],
            'host' => ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(Mailbox::ENCRYPTIONS)],
            'username' => ['required', 'string', 'max:190'],
            'password' => ['nullable', 'string', 'max:190'],
            'department' => ['required', Rule::exists('ticket_departments', 'id')],
        ]);

        $server = [
            'host' => Str::lower($data['host']),
            'port' => (int) $data['port'],
            'encryption' => $data['encryption'],
            'username' => $data['username'],
            'password' => (string) ($data['password'] ?? ''),
        ];
        $saved = MailIntake::server();
        $sameMailbox = $server['host'] === $saved['host'] && $server['port'] === $saved['port'] && $server['username'] === $saved['username'];

        // The saved password only ever goes to the mail server it was entered for.
        if ($server['password'] === '') {
            if (! $sameMailbox || $saved['password'] === '') {
                return back()->withInput($request->except('password'))->withErrors(['password' => __('Enter the password of the mailbox.')]);
            }

            $server['password'] = $saved['password'];
        }

        try {
            $inbox = $mailbox->open($server);
        } catch (Throwable $exception) {
            return back()->withInput($request->except('password'))->with('error', __('Could not open the mailbox: :error', ['error' => Str::limit(mb_scrub($exception->getMessage()), 200)]));
        } finally {
            rescue(fn () => $mailbox->close(), report: false);
        }

        $values = [
            'tickets.mail' => true,
            'tickets.mail_address' => Str::lower($data['address']),
            'tickets.mail_host' => $server['host'],
            'tickets.mail_port' => $server['port'],
            'tickets.mail_encryption' => $server['encryption'],
            'tickets.mail_username' => $server['username'],
            'tickets.mail_password' => $server['password'],
            'tickets.mail_department' => (int) $data['department'],
        ];

        // Only emails that arrive from now on become tickets, not everything already in there.
        if (! $sameMailbox || ! setting('tickets.mail')) {
            $values += ['tickets.mail_validity' => $inbox['validity'], 'tickets.mail_last_uid' => $inbox['last']];
        }

        $settings->setMany($values);
        MailIntake::forgetStatus();
        Activity::log('settings.tickets', "Support mailbox connected: {$values['tickets.mail_address']}");

        return back()->with('status', __('The mailbox is connected. New emails become tickets within a minute.'));
    }

    public function check(MailIntake $intake): RedirectResponse
    {
        try {
            $read = $intake->run();
        } catch (Throwable $exception) {
            return back()->with('error', __('Could not open the mailbox: :error', ['error' => Str::limit(mb_scrub($exception->getMessage()), 200)]));
        }

        return back()->with('status', __('New emails read: :count', ['count' => $read]));
    }

    public function disconnect(Settings $settings): RedirectResponse
    {
        $settings->setMany(['tickets.mail' => false, 'tickets.mail_password' => '']);
        MailIntake::forgetStatus();
        Activity::log('settings.tickets', 'Support mailbox disconnected');

        return back()->with('status', __('The mailbox is disconnected. Clients answer on the ticket page.'));
    }
}
