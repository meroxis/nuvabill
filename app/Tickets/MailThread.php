<?php

namespace App\Tickets;

use App\Models\Ticket;
use Closure;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;

/**
 * Ties emails about a ticket to that ticket, so a client can answer by email.
 *
 * Every ticket email to a client carries a reference in its Message-ID and References headers.
 * Email apps copy these into the answer. The reference holds a code made with the app key, so it
 * cannot be guessed: an answer that has it was written by someone who got the email.
 *
 * It listens to every email Laravel sends instead of changing TemplateMailer, so it also works with
 * add-ons that send the templates in their own look.
 */
class MailThread
{
    private ?Ticket $ticket = null;

    private bool $automatic = false;

    /**
     * Send emails about a ticket to its client. $automatic marks those that answer by themselves,
     * such as "we got your ticket", so other mail systems do not answer back.
     */
    public function during(?Ticket $ticket, Closure $send, bool $automatic = false): mixed
    {
        [$before, $wasAutomatic] = [$this->ticket, $this->automatic];
        [$this->ticket, $this->automatic] = [$ticket, $automatic];

        try {
            return $send();
        } finally {
            [$this->ticket, $this->automatic] = [$before, $wasAutomatic];
        }
    }

    public function prepare(MessageSending $event): void
    {
        if ($this->automatic) {
            $event->message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-replied');
        }

        if ($this->ticket === null || ! Mailbox::isOn()) {
            return;
        }

        $this->addReference($event->message, $this->ticket);
    }

    /**
     * The ticket an email answers, going by a reference in its headers, or null.
     */
    public static function ticketFor(string $headers): ?Ticket
    {
        preg_match_all('/ticket\.(\d{1,12})\.([0-9a-f]{32})\b/', $headers, $matches, PREG_SET_ORDER);

        // The newest reference is the last one. A long list is not worth looking up.
        foreach (array_slice(array_reverse($matches), 0, 20) as [, $number, $code]) {
            $ticket = Ticket::query()->where('number', $number)->first();

            if ($ticket !== null && hash_equals(self::code($ticket), $code)) {
                return $ticket;
            }
        }

        return null;
    }

    private function addReference(Email $message, Ticket $ticket): void
    {
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $host = preg_match('/^[a-z0-9.-]+$/', $host) === 1 ? $host : 'localhost';
        $reference = 'ticket.'.$ticket->number.'.'.self::code($ticket);

        $headers = $message->getHeaders();
        $headers->remove('Message-ID');
        $headers->remove('References');
        // Some mail services give every email a new Message-ID, so References carries it too.
        $headers->addIdHeader('Message-ID', $reference.'.'.bin2hex(random_bytes(8)).'@'.$host);
        $headers->addIdHeader('References', $reference.'@'.$host);
        $message->replyTo((string) setting('tickets.mail_address'));

        $line = '<div style="color:#8a9a9b;font-size:12px;padding:8px 12px;text-align:center">'.e(ReplyText::marker()).'</div>';
        $html = $message->getHtmlBody();

        if (is_string($html)) {
            $message->html((string) preg_replace('/<body[^>]*>/i', '$0'.$line, $html, 1), $message->getHtmlCharset() ?? 'utf-8');
        }
    }

    private static function code(Ticket $ticket): string
    {
        return substr(hash_hmac('sha256', 'ticket-mail|'.$ticket->id.'|'.$ticket->number.'|'.$ticket->client_id, (string) config('app.key')), 0, 32);
    }
}
