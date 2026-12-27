<?php

namespace App\Enums;

/**
 * Where a client's request to cancel a service stands. Open and confirmed requests are live: the
 * service gets no new renewal invoices while it has one.
 */
enum CancellationStatus: string
{
    case Open = 'open';
    case Confirmed = 'confirmed';
    case Declined = 'declined';
    case Withdrawn = 'withdrawn';
    case Completed = 'completed';

    /**
     * @return list<self>
     */
    public static function live(): array
    {
        return [self::Open, self::Confirmed];
    }

    public function isLive(): bool
    {
        return in_array($this, self::live(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Open => __('Open'),
            self::Confirmed => __('Confirmed'),
            self::Declined => __('Declined'),
            self::Withdrawn => __('Withdrawn'),
            self::Completed => __('Service ended'),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Open => 'warn',
            self::Confirmed => 'info',
            self::Declined, self::Withdrawn, self::Completed => 'muted',
        };
    }
}
