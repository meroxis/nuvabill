<?php

namespace App\Auth;

use App\Mail\TemplateMailer;
use App\Models\Client;
use App\Support\Activity;
use App\Support\Locales;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * New clients confirm their email address with a link sent to it (Settings → Security).
 *
 * Only clients who sign up while this is on are asked. The link works only for the signed-in client
 * it was made for: someone who gets the email because another person typed their address cannot
 * confirm that person's account by clicking, and neither can a mail scanner that opens links.
 */
class EmailConfirmation
{
    public const OFF = 'off';

    public const REMIND = 'remind';

    public const REQUIRED = 'required';

    private const LINK_DAYS = 3;

    private const RESEND_SECONDS = 60;

    public function __construct(private TemplateMailer $mailer) {}

    public static function mode(): string
    {
        $mode = setting('security.client_email_confirmation');

        return in_array($mode, [self::OFF, self::REMIND, self::REQUIRED], true) ? $mode : self::OFF;
    }

    /**
     * Whether this client still has to confirm their address.
     */
    public static function isWaiting(Client $client): bool
    {
        return self::mode() !== self::OFF && $client->must_confirm_email && $client->email_verified_at === null;
    }

    /**
     * Whether the client area stays closed until they do.
     */
    public static function blocks(Client $client): bool
    {
        return self::mode() === self::REQUIRED && self::isWaiting($client);
    }

    /**
     * Ask a client who just signed up, unless their address is confirmed already.
     */
    public function begin(Client $client): void
    {
        if (self::mode() === self::OFF || $client->email_verified_at !== null) {
            return;
        }

        $client->forceFill(['must_confirm_email' => true])->save();
        $this->send($client);
    }

    /**
     * Email the link. Returns false when one was sent less than a minute ago or the email failed.
     */
    public function send(Client $client): bool
    {
        // The address is part of the key, so a corrected address gets its link at once.
        $key = 'email-confirmation:'.$client->id.':'.sha1((string) $client->email);

        if (! Cache::add($key, true, self::RESEND_SECONDS)) {
            return false;
        }

        $locale = Locales::forClient($client);
        $text = fn (string $line, array $replace = []): string => __($line, $replace, $locale);

        // Values go in as placeholders, so a name can never add a link of its own to this email.
        $sent = $this->mailer->sendText((string) $client->email, $client->name, $text('Confirm your email address'), implode("\n\n", [
            $text('Hi :name,', ['name' => '{{ client.first_name }}']),
            $text('Please confirm that this is the email address of your :company account.', ['company' => '{{ company.name }}']),
            '['.$text('Confirm my email address').']({{ confirm_url }})',
            $text('The link works for :days days. Sign in when we ask you to.', ['days' => self::LINK_DAYS]),
            $text('If you did not create this account, ignore this email.'),
        ]), ['client' => TemplateMailer::clientContext($client), 'confirm_url' => $this->link($client)]);

        if (! $sent) {
            Cache::forget($key);
        }

        return $sent;
    }

    public function link(Client $client): string
    {
        // Signed without the host name, so it also works behind a proxy or with "www.".
        return url(URL::temporarySignedRoute('client.email.verify', now()->addDays(self::LINK_DAYS), [
            'id' => $client->id,
            'hash' => self::hash($client),
        ], absolute: false));
    }

    /**
     * Confirm the address when the opened link is valid, for this client and for the address they
     * have now.
     */
    public function confirm(Request $request, Client $client, string $id, string $hash): bool
    {
        if (! $request->hasValidRelativeSignature() || (string) $client->id !== $id || ! hash_equals(self::hash($client), $hash)) {
            return false;
        }

        if ($client->email_verified_at === null) {
            $client->forceFill(['email_verified_at' => now()])->save();
            Activity::log('client.email_confirmed', "{$client->name} confirmed the email address {$client->email}", $client, $client, $client);
        }

        return true;
    }

    private static function hash(Client $client): string
    {
        return hash('sha256', (string) $client->email);
    }
}
