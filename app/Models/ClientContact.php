<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Another person of a client who gets copies of some emails, for example a bookkeeper who gets the
 * invoices. A contact has no sign-in.
 */
class ClientContact extends Model
{
    public const MAX_PER_CLIENT = 10;

    /**
     * What a contact can get copies of, with the email templates in each group. Emails about signing
     * in, new services (they may hold sign-in details) and license keys go to the client only, so
     * any template that is not listed here is never copied.
     *
     * @var array<string, list<string>>
     */
    public const EMAILS = [
        'gets_billing' => ['order.confirmation', 'invoice.*', 'quote.*', 'payment.method_expiring'],
        'gets_services' => ['service.suspended', 'service.unsuspended', 'service.plan_changed', 'service.resources_changed', 'domain.*'],
        'gets_support' => ['ticket.*'],
    ];

    protected $fillable = ['name', 'email', 'phone', 'gets_billing', 'gets_services', 'gets_support'];

    protected function casts(): array
    {
        return [
            'gets_billing' => 'boolean',
            'gets_services' => 'boolean',
            'gets_support' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return Attribute<never, string>
     */
    protected function email(): Attribute
    {
        return Attribute::set(fn (string $value): string => Str::lower(trim($value)));
    }

    /**
     * The group an email template belongs to, or null when contacts never get it.
     */
    public static function groupOf(string $template): ?string
    {
        foreach (self::EMAILS as $group => $templates) {
            if (Str::is($templates, $template)) {
                return $group;
            }
        }

        return null;
    }

    /**
     * What this contact gets, in words.
     *
     * @return list<string>
     */
    public function getsLabels(): array
    {
        return array_values(array_filter([
            $this->gets_billing ? __('Billing') : null,
            $this->gets_services ? __('Services') : null,
            $this->gets_support ? __('Support') : null,
        ]));
    }
}
