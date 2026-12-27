<?php

namespace App\Models;

use App\Tickets\Attachments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Number;

/**
 * A file on a ticket message. The file is kept in private storage under a random name and only
 * leaves through the ticket's download address, for the client who owns the ticket and for staff.
 */
class TicketAttachment extends Model
{
    protected $fillable = ['ticket_reply_id', 'name', 'path', 'mime', 'size'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    /**
     * @return BelongsTo<TicketReply, $this>
     */
    public function reply(): BelongsTo
    {
        return $this->belongsTo(TicketReply::class, 'ticket_reply_id');
    }

    public function sizeLabel(): string
    {
        return Number::fileSize($this->size, maxPrecision: 1);
    }

    /**
     * Pictures open in the browser; every other file is downloaded.
     */
    public function isPicture(): bool
    {
        return in_array($this->mime, Attachments::PICTURES, true);
    }
}
