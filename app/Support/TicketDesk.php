<?php

namespace App\Support;

use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Mail\TemplateMailer;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketReply;
use App\Tickets\Attachments;
use App\Tickets\MailThread;
use Illuminate\Support\Facades\DB;

/**
 * Opens support tickets and records replies from clients and staff, with the matching emails.
 */
class TicketDesk
{
    public function __construct(private TemplateMailer $mailer, private MailThread $thread) {}

    /**
     * $files are checked files (see {@see Attachments}), and $channel is where the message was
     * written when it did not come from the site, for example "email".
     *
     * @param  list<array{name: string, path: string}>  $files
     */
    public function open(
        Client $client,
        TicketDepartment $department,
        string $subject,
        string $message,
        TicketPriority $priority = TicketPriority::Medium,
        ?Service $service = null,
        array $files = [],
        ?string $channel = null,
    ): Ticket {
        $ticket = DB::transaction(function () use ($client, $department, $subject, $message, $priority, $service, $files, $channel): Ticket {
            $ticket = Ticket::create([
                'number' => $this->uniqueNumber(),
                'client_id' => $client->id,
                'ticket_department_id' => $department->id,
                'service_id' => $service?->id,
                'subject' => $subject,
                'status' => TicketStatus::Open,
                'priority' => $priority,
                'last_reply_at' => now(),
            ]);

            $ticket->setRelation('firstMessage', $this->addReply($ticket, $client, $message, $files, $channel));

            return $ticket;
        });

        $ticket->load('department', 'client');

        Activity::log('ticket.opened', "Ticket #{$ticket->number} opened: {$subject}", $ticket, $client);
        $this->thread->during($ticket, fn () => $this->mailer->send('ticket.opened', $client, TemplateMailer::ticketContext($ticket)), automatic: true);
        $this->notifyStaff($ticket, 'admin.ticket_opened', self::withFileNames($message, $ticket->getRelation('firstMessage')));

        TicketOpened::dispatch($ticket, $ticket->getRelation('firstMessage'));

        return $ticket;
    }

    /**
     * Open a ticket about a client where the first message comes from the company, for example from
     * an automation. Staff are told as for any new ticket; the client only when asked.
     */
    public function openFromCompany(
        Client $client,
        TicketDepartment $department,
        string $subject,
        string $message,
        TicketPriority $priority = TicketPriority::Medium,
        ?Service $service = null,
        bool $notifyClient = false,
    ): Ticket {
        $ticket = DB::transaction(function () use ($client, $department, $subject, $message, $priority, $service): Ticket {
            $ticket = Ticket::create([
                'number' => $this->uniqueNumber(),
                'client_id' => $client->id,
                'ticket_department_id' => $department->id,
                'service_id' => $service?->id,
                'subject' => mb_substr($subject, 0, 190),
                'status' => TicketStatus::Open,
                'priority' => $priority,
                'last_reply_at' => now(),
            ]);

            // A company message without a staff member: shown with the company name.
            $ticket->replies()->create(['author_type' => 'admin', 'author_id' => null, 'message' => $message]);

            return $ticket;
        });

        $ticket->load('department', 'client');

        Activity::log('ticket.opened', "Ticket #{$ticket->number} opened by an automation: {$subject}", $ticket);
        $this->notifyStaff($ticket, 'admin.ticket_opened', $message);

        if ($notifyClient) {
            $this->thread->during($ticket, fn () => $this->mailer->send('ticket.opened', $client, TemplateMailer::ticketContext($ticket)), automatic: true);
        }

        return $ticket;
    }

    /**
     * @param  list<array{name: string, path: string}>  $files
     */
    public function replyAsClient(Ticket $ticket, Client $client, string $message, array $files = [], ?string $channel = null): TicketReply
    {
        $reply = $this->addReply($ticket, $client, $message, $files, $channel);
        $ticket->update(['status' => TicketStatus::CustomerReply, 'last_reply_at' => now(), 'closed_at' => null]);

        $this->notifyStaff($ticket, 'admin.ticket_reply', self::withFileNames($message, $reply));

        TicketReplied::dispatch($ticket, $reply);

        return $reply;
    }

    /**
     * When the reply was translated for the client, $message is what the client gets and
     * $original what the staff member wrote.
     *
     * @param  list<array{name: string, path: string}>  $files
     */
    public function replyAsStaff(Ticket $ticket, Admin $admin, string $message, TicketStatus $status = TicketStatus::Answered, ?string $original = null, ?string $language = null, array $files = []): TicketReply
    {
        $reply = $this->addReply($ticket, $admin, $message, $files);

        if ($original !== null) {
            $reply->forceFill(['original_message' => $original, 'language' => $language])->save();
        }

        $ticket->update([
            'status' => $status,
            'last_reply_at' => now(),
            'closed_at' => $status === TicketStatus::Closed ? now() : null,
        ]);

        Activity::log('ticket.replied', "Replied to ticket #{$ticket->number}", $ticket);
        $this->thread->during($ticket, fn () => $this->mailer->send('ticket.reply', $ticket->client, TemplateMailer::ticketContext($ticket) + [
            'reply' => ['message' => self::withFileNames($message, $reply, Locales::forClient($ticket->client)), 'author' => $admin->name],
        ]));

        TicketReplied::dispatch($ticket, $reply);

        return $reply;
    }

    public function close(Ticket $ticket): void
    {
        $ticket->update(['status' => TicketStatus::Closed, 'closed_at' => now()]);
        Activity::log('ticket.closed', "Ticket #{$ticket->number} closed", $ticket);
    }

    /**
     * @param  list<array{name: string, path: string}>  $files
     */
    private function addReply(Ticket $ticket, Client|Admin $author, string $message, array $files = [], ?string $channel = null): TicketReply
    {
        return DB::transaction(function () use ($ticket, $author, $message, $files, $channel): TicketReply {
            if ($author instanceof Client && $files !== []) {
                Attachments::holdDailyLimit($author, $files);
            }

            $reply = $ticket->replies()->create([
                'author_type' => $author->getMorphClass(),
                'author_id' => $author->getKey(),
                'message' => $message,
                'ip_address' => app()->runningInConsole() ? null : request()->ip(),
                'channel' => $channel,
            ]);

            Attachments::store($reply, $files);

            return $reply;
        });
    }

    /**
     * The message for an email or chat app, with the names of its files. The files themselves stay
     * on the ticket page, behind the sign-in.
     */
    private static function withFileNames(string $message, TicketReply $reply, ?string $locale = null): string
    {
        $names = $reply->attachments()->pluck('name');

        return $names->isEmpty() ? $message : $message."\n\n".__('Attached files, on the ticket page: :files', ['files' => $names->implode(', ')], $locale ?? Locales::default());
    }

    private function notifyStaff(Ticket $ticket, string $template, string $message): void
    {
        $ticket->loadMissing('department', 'client');
        $email = $ticket->department->email ?: (string) setting('company.email');

        if ($email === '') {
            return;
        }

        $this->mailer->sendTo($template, $email, (string) setting('company.name'), TemplateMailer::ticketContext($ticket) + [
            'reply' => ['message' => $message, 'author' => $ticket->client->name],
            'admin_url' => route('admin.tickets.show', $ticket),
        ]);
    }

    private function uniqueNumber(): string
    {
        do {
            $number = (string) random_int(100000, 999999);
        } while (Ticket::query()->where('number', $number)->exists());

        return $number;
    }
}
