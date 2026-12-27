<?php

namespace App\Tickets;

use App\Enums\ClientStatus;
use App\Mail\TemplateMailer;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketEmail;
use App\Support\Locales;
use App\Support\Settings;
use App\Support\TicketDesk;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turns emails in the support mailbox into tickets and replies.
 *
 * Anyone can write any address into an email as the sender, so that alone proves nothing. An email
 * only counts as written by a client when either
 *
 * - it answers a ticket email and carries that ticket's secret reference ({@see MailThread}), and it
 *   comes from the address of the client who owns the ticket, or
 * - it is signed by the mail server of the client's address ({@see DkimVerifier}) and was sent to
 *   the support address.
 *
 * All other emails are left unread in the mailbox. When someone real probably waits for an answer,
 * they are told where to write instead.
 */
class MailIntake
{
    private const EMAILS_PER_RUN = 50;

    private const SECONDS_PER_RUN = 45;

    /**
     * Files grow by a third inside an email, so this fits about 18 MB of files.
     */
    public const MAX_BYTES = 25 * 1024 * 1024;

    private const PER_CLIENT_AN_HOUR = 20;

    private const STATUS = 'nuvabill.ticket-mail.status';

    private const TRYING = 'nuvabill.ticket-mail.trying';

    public function __construct(
        private Mailbox $mailbox,
        private Settings $settings,
        private TicketDesk $desk,
        private DkimVerifier $dkim,
        private TemplateMailer $mailer,
        private MailThread $thread,
    ) {}

    /**
     * Read what is new. Returns how many emails were read.
     */
    public function run(): int
    {
        // The settings page can start a run too, and an email must never be read by two at once.
        $lock = Cache::lock('nuvabill.ticket-mail', 600);

        if (! Mailbox::isOn() || ! $lock->get()) {
            return 0;
        }

        try {
            $read = $this->readNew();
            self::remember(null);

            return $read;
        } catch (Throwable $exception) {
            self::remember($exception->getMessage());

            throw $exception;
        } finally {
            rescue(fn () => $this->mailbox->close(), report: false);
            $lock->release();
        }
    }

    /**
     * When the mailbox was last read, and what went wrong since when, if anything.
     *
     * @return array{checked_at: int|null, error: string|null, failing_since: int|null}
     */
    public static function status(): array
    {
        return (array) Cache::get(self::STATUS, []) + ['checked_at' => null, 'error' => null, 'failing_since' => null];
    }

    public static function forgetStatus(): void
    {
        Cache::forget(self::STATUS);
        Cache::forget(self::TRYING);
    }

    /**
     * @return array{host: string, port: int, encryption: string, username: string, password: string}
     */
    public static function server(): array
    {
        return [
            'host' => (string) setting('tickets.mail_host'),
            'port' => (int) setting('tickets.mail_port'),
            'encryption' => (string) setting('tickets.mail_encryption'),
            'username' => (string) setting('tickets.mail_username'),
            'password' => (string) setting('tickets.mail_password'),
        ];
    }

    private function readNew(): int
    {
        $started = microtime(true);
        $inbox = $this->mailbox->open(self::server());
        $last = (int) setting('tickets.mail_last_uid');

        // The mail server numbered its emails anew, for example after a move. The old numbers say
        // nothing now, so all emails since the last good run are looked at again: those already read
        // are known.
        if ((int) setting('tickets.mail_validity') !== $inbox['validity']) {
            $last = $this->lastBeforeRenumbering($inbox['last']);
            $this->settings->setMany(['tickets.mail_validity' => $inbox['validity'], 'tickets.mail_last_uid' => $last]);
        }

        $read = 0;

        foreach ($this->mailbox->after($last, self::EMAILS_PER_RUN) as $uid) {
            if (microtime(true) - $started > self::SECONDS_PER_RUN) {
                break;
            }

            $email = $this->readOne($uid);

            if ($email !== null && $email->result !== TicketEmail::SKIPPED) {
                rescue(fn () => $this->mailbox->markRead($uid));
            }

            $this->settings->set('tickets.mail_last_uid', $uid);
            $read++;
        }

        return $read;
    }

    /**
     * Where to go on in a mailbox with new numbers. A day is added, for clocks and time zones that
     * differ.
     *
     * The day an email was received is best: the sender cannot get it wrong. But after some moves
     * every email counts as received today. So that day is only used when it leaves out at least the
     * oldest email, and else the date the sender wrote.
     */
    private function lastBeforeRenumbering(int $newest): int
    {
        $status = self::status();
        $time = $status['failing_since'] ?? $status['checked_at'] ?? TicketEmail::query()->latest('id')->first()?->created_at?->getTimestamp();

        if ($time === null) {
            return max(0, $newest - self::EMAILS_PER_RUN);
        }

        $since = Carbon::createFromTimestamp($time)->subDay();
        $first = $this->mailbox->firstReceivedSince($since);

        if ($first !== null && $first === ($this->mailbox->after(0, 1)[0] ?? null)) {
            $first = $this->mailbox->firstSentSince($since);
        }

        return $first === null ? $newest : $first - 1;
    }

    /**
     * One email that cannot be read must not hold up all others: after an error it is skipped, and
     * so is one that made PHP itself stop twice.
     */
    private function readOne(int $uid): ?TicketEmail
    {
        $tries = Cache::get(self::TRYING);
        $tries = is_array($tries) && $tries['uid'] === $uid ? $tries['tries'] + 1 : 1;
        Cache::put(self::TRYING, ['uid' => $uid, 'tries' => $tries], 86400);

        if ($tries > 2) {
            return $this->log(hash('sha256', 'unreadable|'.setting('tickets.mail_validity').'|'.$uid), null, null, TicketEmail::SKIPPED, 'unreadable');
        }

        if ($this->mailbox->size($uid) > self::MAX_BYTES) {
            return $this->log(hash('sha256', 'large|'.setting('tickets.mail_validity').'|'.$uid), null, null, TicketEmail::SKIPPED, 'large');
        }

        $source = $this->mailbox->source($uid);

        try {
            $email = $this->handle($source);
        } catch (Throwable $exception) {
            report($exception);
            $email = $this->log(hash('sha256', $source), null, null, TicketEmail::SKIPPED, 'unreadable');
        }

        Cache::forget(self::TRYING);

        return $email;
    }

    /**
     * Handle the source of one email. Null when it was handled before.
     */
    public function handle(string $source): ?TicketEmail
    {
        $email = new InboundEmail($source);
        $from = $email->from();
        $client = $from === null ? null : $this->client($from);
        $skip = fn (string $reason, ?string $fingerprint = null): TicketEmail => $this->log($fingerprint ?? $email->fingerprint(), $from, $email->subject(), TicketEmail::SKIPPED, $reason, $client);

        if (TicketEmail::query()->where('fingerprint', $email->fingerprint())->exists()) {
            return null;
        }

        if ($from === null) {
            return $skip('unreadable');
        }

        if ($this->isOwn($from)) {
            return $skip('own');
        }

        if ($email->isAutomatic()) {
            return $skip('automatic');
        }

        if ($client === null && Admin::query()->where('email', $from)->exists()) {
            return $skip('own');
        }

        $ticket = MailThread::ticketFor($email->references());
        $fingerprint = $email->fingerprint();

        if ($client === null || $ticket === null || $ticket->client_id !== $client->id) {
            $signature = $email->isTo((string) setting('tickets.mail_address')) ? $this->dkim->signature($source, $from) : null;

            if ($client === null) {
                if ($signature !== null) {
                    $this->tell($from, null);
                }

                return $skip('unknown');
            }

            if ($signature === null) {
                if ($client->status !== ClientStatus::Closed) {
                    $this->tell($client->email, $client);
                }

                return $skip('unconfirmed');
            }

            // The same signed email sent again by someone else, with only its Message-ID changed.
            $signed = hash('sha256', 'signed|'.$signature);

            if (TicketEmail::query()->where('fingerprint', $signed)->exists()) {
                return null;
            }

            $fingerprint = $signed;
            $number = $email->ticketNumber();
            $ticket = $number === null ? null : Ticket::query()->where('number', $number)->where('client_id', $client->id)->first();
        }

        if ($client->status === ClientStatus::Closed) {
            return $skip('closed', $fingerprint);
        }

        if (! RateLimiter::attempt('ticket-mail:'.$client->id, self::PER_CLIENT_AN_HOUR, fn (): bool => true, 3600)) {
            return $skip('limit', $fingerprint);
        }

        return $this->save($email, $fingerprint, $client, $ticket);
    }

    private function save(InboundEmail $email, string $fingerprint, Client $client, ?Ticket $ticket): TicketEmail
    {
        $folder = storage_path('app/private/ticket-mail-'.Str::random(20));
        File::ensureDirectoryExists($folder, 0700);

        try {
            [$files, $notSaved] = $this->files($email->saveFiles($folder), $client);
            // What fits in the message column, also in languages with several bytes a letter.
            $message = trim(mb_strcut(mb_substr($email->text(), 0, 19000), 0, 60000));
            $message = $message !== '' ? $message : __('(No text)', [], Locales::forClient($client));

            // Logged first, so an error further on never makes the same email count twice.
            $log = $this->log($fingerprint, $email->from(), $email->subject(), $ticket === null ? TicketEmail::OPENED : TicketEmail::REPLIED, null, $client);

            $send = function (array $files, array $notSaved) use ($email, $client, $ticket, $message): Ticket {
                if ($notSaved !== []) {
                    $message .= "\n\n".__('Files that could not be saved: :files', ['files' => implode(', ', array_slice($notSaved, 0, 10))], Locales::forClient($client));
                }

                if ($ticket !== null) {
                    $this->desk->replyAsClient($ticket, $client, $message, $files, 'email');

                    return $ticket;
                }

                $subject = $email->newSubject();

                return $this->desk->open($client, $this->department(), $subject !== '' ? $subject : __('(No subject)', [], Locales::forClient($client)), $message, files: $files, channel: 'email');
            };

            try {
                try {
                    $ticket = $send($files, $notSaved);
                } catch (AttachmentsNotSaved|ValidationException $exception) {
                    // Nothing was saved: the disk is full, or another message just used up the daily
                    // limit. What the client wrote must not get lost with the files.
                    if ($files === [] || ($exception instanceof ValidationException && ! isset($exception->errors()['files']))) {
                        throw $exception;
                    }

                    if ($exception instanceof AttachmentsNotSaved) {
                        report($exception);
                    }

                    $ticket = $send([], [...array_map(fn (array $file): string => Attachments::cleanName($file['name']), $files), ...$notSaved]);
                }
            } catch (Throwable $exception) {
                report($exception);
                $log->update(['result' => TicketEmail::SKIPPED, 'reason' => 'unreadable']);

                return $log;
            }

            $log->update(['ticket_id' => $ticket->id]);

            return $log;
        } finally {
            File::deleteDirectory($folder);
        }
    }

    /**
     * Split the files of an email into those that can be saved and the names of those that cannot.
     *
     * @param  list<array{name: string, path: string}>  $files
     * @return array{0: list<array{name: string, path: string}>, 1: list<string>}
     */
    private function files(array $files, Client $client): array
    {
        $good = [];
        $notSaved = [];
        $left = Attachments::bytesLeftToday($client);

        foreach ($files as $file) {
            $size = (int) filesize($file['path']);

            if (Attachments::enabled() && count($good) < Attachments::MAX_FILES && $size <= $left && Attachments::problem($file['path'], $file['name']) === null) {
                $good[] = $file;
                $left -= $size;
            } else {
                $notSaved[] = Attachments::cleanName($file['name']);
            }
        }

        return [$good, $notSaved];
    }

    /**
     * The client with exactly this address. MySQL also finds addresses that only look alike, such as
     * "öwner@" for "owner@".
     */
    private function client(string $address): ?Client
    {
        return Client::query()->where('email', $address)->get()->first(fn (Client $client): bool => mb_strtolower((string) $client->email) === $address);
    }

    /**
     * Emails this site sent itself, for example a staff alert that goes to the support address.
     */
    private function isOwn(string $address): bool
    {
        return in_array($address, array_map(fn (mixed $own): string => mb_strtolower(trim((string) $own)), [
            setting('tickets.mail_address'), setting('mail.from_address'), config('mail.from.address'),
        ]), true);
    }

    private function department(): TicketDepartment
    {
        return TicketDepartment::query()->find(setting('tickets.mail_department'))
            ?? TicketDepartment::query()->orderBy('sort_order')->orderBy('id')->firstOrFail();
    }

    /**
     * Tell someone why their email did not become a ticket: at most once a day, and never with
     * anything they wrote, so this cannot be used to send text to others.
     */
    private function tell(string $address, ?Client $client): void
    {
        if (! Cache::add('ticket-mail-told:'.hash('sha256', $address), true, 86400)) {
            return;
        }

        $locale = $client === null ? Locales::default() : Locales::forClient($client);

        [$subject, $body] = Locales::in($locale, fn (): array => $client === null ? [
            __('Your email did not open a ticket'),
            __('We got your email, but no client account has this address, so no ticket was opened. Please write from the address of your account, or sign in and open a ticket:'),
        ] : [
            __('Your email did not open a ticket'),
            __('We got an email with your address, but could not confirm that you sent it, so no ticket was opened. If it was you, please open a ticket here. If not, you can ignore this email:'),
        ]);

        $this->thread->during(null, fn () => $this->mailer->sendText($address, $client?->name ?? '', $subject, "{$body}\n\n{{ link_url }}\n\n{{ company.name }}", [
            'link_url' => route('client.tickets.create'),
        ]), automatic: true);
    }

    private function log(string $fingerprint, ?string $from, ?string $subject, string $result, ?string $reason, ?Client $client = null): TicketEmail
    {
        return TicketEmail::query()->firstOrCreate(['fingerprint' => $fingerprint], ['from_address' => $from, 'subject' => $subject, 'result' => $result, 'reason' => $reason, 'client_id' => $client?->id]);
    }

    private static function remember(?string $error): void
    {
        Cache::forever(self::STATUS, [
            'checked_at' => now()->getTimestamp(),
            'error' => $error === null ? null : Str::limit(mb_scrub($error), 300),
            'failing_since' => $error === null ? null : (self::status()['failing_since'] ?? now()->getTimestamp()),
        ]);
    }
}
