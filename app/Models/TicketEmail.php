<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One email read from the support mailbox, and what became of it: a new ticket, a reply on a
 * ticket, or skipped with a reason. The text of the email is not kept here.
 */
class TicketEmail extends Model
{
    public const OPENED = 'opened';

    public const REPLIED = 'replied';

    public const SKIPPED = 'skipped';

    protected $fillable = ['fingerprint', 'from_address', 'subject', 'result', 'reason', 'ticket_id', 'client_id'];

    /**
     * @return BelongsTo<Ticket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function resultLabel(): string
    {
        return match ($this->result) {
            self::OPENED => __('Ticket opened'),
            self::REPLIED => __('Reply added'),
            default => match ($this->reason) {
                'unknown' => __('Skipped: no client has this address'),
                'unconfirmed' => __('Skipped: the sender could not be confirmed'),
                'closed' => __('Skipped: the client account is closed'),
                'automatic' => __('Skipped: automatic email'),
                'own' => __('Skipped: sent by this site or by staff'),
                'limit' => __('Skipped: too many emails from this client'),
                'large' => __('Skipped: the email is too large'),
                default => __('Skipped: the email could not be read'),
            },
        };
    }
}
