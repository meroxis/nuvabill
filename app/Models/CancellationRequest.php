<?php

namespace App\Models;

use App\Enums\CancellationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A client asked to cancel a service, now or at the end of the period they paid for. Only staff end
 * the service; see App\Billing\ServiceCancellations.
 */
class CancellationRequest extends Model
{
    /** As soon as staff have handled it. */
    public const WHEN_NOW = 'now';

    /** At the end of the paid period: ends_on is the service's next due date. */
    public const WHEN_PERIOD_END = 'period_end';

    protected $fillable = [
        'service_id',
        'client_id',
        'admin_id',
        'timing',
        'ends_on',
        'reason',
        'status',
        'staff_reply',
        'handled_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => CancellationStatus::class,
            'ends_on' => 'immutable_date',
            'handled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Service, $this>
     */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * The staff member who handled it last.
     *
     * @return BelongsTo<Admin, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->whereIn('status', CancellationStatus::live());
    }

    /**
     * What staff must act on now: requests nobody has looked at, and confirmed ones whose day has come.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNeedsStaff(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('status', CancellationStatus::Open)
            ->orWhere(fn (Builder $query) => $query
                ->where('status', CancellationStatus::Confirmed)
                ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '<=', today()))));
    }

    public function isAtPeriodEnd(): bool
    {
        return $this->timing === self::WHEN_PERIOD_END;
    }

    /**
     * When the service should end, in words, in the current language.
     */
    public function whenLabel(): string
    {
        return $this->isAtPeriodEnd() && $this->ends_on !== null
            ? __('At the end of the paid period, :date', ['date' => $this->ends_on->translatedFormat('d M Y')])
            : __('As soon as possible');
    }

    /**
     * The same in short, for lists that otherwise show the next renewal.
     */
    public function shortLabel(): string
    {
        return $this->isAtPeriodEnd() && $this->ends_on !== null
            ? __('Ends :date', ['date' => $this->ends_on->translatedFormat('d M Y')])
            : __('Cancellation requested');
    }
}
