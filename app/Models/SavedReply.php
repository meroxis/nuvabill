<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An answer staff wrote once and insert into ticket replies. The text can hold the placeholders
 * in PLACEHOLDERS, which are filled in for the ticket it is inserted into.
 */
class SavedReply extends Model
{
    /**
     * The placeholders a saved reply can hold, written as {{ client.first_name }}.
     */
    public const PLACEHOLDERS = ['client.first_name', 'client.name', 'ticket.number', 'ticket.subject', 'staff.name', 'company.name'];

    protected $fillable = ['title', 'body'];

    /**
     * The text with its placeholders filled in for one ticket and the staff member who replies.
     * Plain text: it goes into the reply box, where staff read it before sending.
     */
    public function textFor(Ticket $ticket, Admin $staff): string
    {
        $values = [
            'client.first_name' => (string) $ticket->client?->first_name,
            'client.name' => (string) $ticket->client?->name,
            'ticket.number' => (string) $ticket->number,
            'ticket.subject' => (string) $ticket->subject,
            'staff.name' => (string) $staff->name,
            'company.name' => (string) setting('company.name'),
        ];

        return (string) preg_replace_callback(
            '/\{\{\s*([a-z_.]+)\s*\}\}/',
            fn (array $match): string => $values[$match[1]] ?? $match[0],
            $this->body,
        );
    }
}
