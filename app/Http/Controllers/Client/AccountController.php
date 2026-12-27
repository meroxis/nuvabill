<?php

namespace App\Http\Controllers\Client;

use App\Auth\ClientRegistrar;
use App\Auth\EmailConfirmation;
use App\Auth\Social\SocialLogin;
use App\Auth\ViewAsClient;
use App\Chat\LinkCodes;
use App\Chat\Telegram;
use App\Chat\WhatsApp;
use App\Http\Controllers\Controller;
use App\Mail\TemplateMailer;
use App\Models\ChatLink;
use App\Models\Client;
use App\Security\EmailCode;
use App\Security\OwnerCheck;
use App\Security\Totp;
use App\Support\Activity;
use App\Support\Countries;
use App\Support\Locales;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function edit(Request $request, SocialLogin $social, EmailCode $codes): View
    {
        $client = $request->user('web');
        // The QR code and key of an app setup are only shown to the session that started it with
        // the owner's proof, see TwoFactorController.
        $settingUpApp = TwoFactorController::isSettingUpApp($request, $client);

        return view('theme::client.account', [
            'client' => $client,
            'countries' => Countries::all(),
            'socialProviders' => $social->enabled(),
            'socialAccounts' => $client->socialAccounts()->get()->keyBy('provider'),
            'passkeys' => $client->passkeys()->latest('id')->get(),
            'twoFactor' => [
                'mode' => (string) setting('security.client_two_factor'),
                'methods' => (array) setting('security.client_two_factor_methods'),
                'settingUpApp' => $settingUpApp,
                'qrCode' => $settingUpApp ? Totp::qrCodeSvg(Totp::provisioningUri((string) $client->two_factor_secret, $client->email, (string) setting('company.name'))) : null,
                'emailPending' => ! $client->hasTwoFactorEnabled() && $codes->isPending($client, 'setup'),
                'recoveryCodes' => session('recovery_codes'),
            ],
            'chat' => $this->chatApps($client),
        ]);
    }

    /**
     * Disconnect a Telegram chat or WhatsApp number from the account.
     */
    public function disconnectChat(Request $request, ChatLink $chatLink): RedirectResponse
    {
        abort_unless($chatLink->client_id === $request->user('web')->id, 404);
        $chatLink->delete();

        return back()->with('status', __(':app is disconnected. You will not get messages there anymore.', ['app' => $chatLink->channelLabel()]));
    }

    /**
     * "Get alerts on your phone": a QR code and a link per chat app the company connected, and the
     * chats this client already linked. Null when the company uses no chat app.
     *
     * @return array{apps: list<array{name: string, url: string, qr: string}>, links: Collection<int, ChatLink>}|null
     */
    private function chatApps(Client $client): ?array
    {
        // The link code in these QR codes connects a phone to the account, so staff never see it.
        if (ViewAsClient::isActive()) {
            return null;
        }

        $telegram = app(Telegram::class);
        $whatsApp = app(WhatsApp::class);
        $links = ChatLink::query()->where('client_id', $client->id)->oldest('id')->get();

        if (! $telegram->isConnected() && ! $whatsApp->isConnected() && $links->isEmpty()) {
            return null;
        }

        $code = LinkCodes::for($client);
        $apps = [];

        if ($telegram->isConnected()) {
            $apps[] = ['name' => 'Telegram', 'url' => $telegram->link($code)];
        }

        if ($whatsApp->isConnected() && $whatsApp->number() !== '') {
            $apps[] = ['name' => 'WhatsApp', 'url' => $whatsApp->link($code)];
        }

        return [
            'apps' => array_map(fn (array $app): array => $app + ['qr' => Totp::qrCodeSvg($app['url'])], $apps),
            'links' => $links,
        ];
    }

    public function update(Request $request, OwnerCheck $owner, TemplateMailer $mailer): RedirectResponse
    {
        $client = $request->user('web');

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'company_name' => ['nullable', 'string', 'max:150'],
            'email' => ClientRegistrar::emailRules($client->id),
            'phone' => ['nullable', 'string', 'max:40'],
            'address_1' => ['nullable', 'string', 'max:190'],
            'address_2' => ['nullable', 'string', 'max:190'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'country' => ['required', Rule::in(array_keys(Countries::all()))],
            'tax_id' => ['nullable', 'string', 'max:64'],
        ]);

        $oldEmail = (string) $client->email;
        $emailChanged = Str::lower(trim($data['email'])) !== Str::lower($oldEmail);

        // Password resets and sign-in codes go to this email, so changing it needs proof that this is
        // the account owner and not someone with a stolen session.
        if ($emailChanged) {
            $owner->confirm($request, $client, 'details_');
        }

        $client->update($data);

        if ($emailChanged) {
            Activity::log('client.email_changed', "Client changed their email from {$oldEmail} to {$client->email}", $client);
            $this->tellOldAddress($mailer, $client, $oldEmail);

            // The new address is not confirmed yet, so ask for that where the site asks new clients.
            if (EmailConfirmation::mode() !== EmailConfirmation::OFF) {
                app(EmailConfirmation::class)->send($client);
            }
        }

        Activity::log('client.profile', 'Client updated their details', $client);

        return back()->with('status', __('Your details were saved.'));
    }

    public function password(Request $request, EmailCode $codes): RedirectResponse
    {
        $client = $request->user('web');

        // Clients who signed up with Google, GitHub or Facebook choose their first password without an
        // old one, but with a code sent to their email.
        $request->validate([
            'current_password' => $client->has_password ? ['required', 'current_password:web'] : ['nullable'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'remove_other_sign_ins' => ['sometimes', 'boolean'],
        ]);

        $hadPassword = (bool) $client->has_password;

        if (! $hadPassword) {
            $codes->confirm($client, $request->input('email_code'));
        }

        // The new password signs out every other session (auth.session) and remember-me cookie.
        // This session stays signed in: the guard holds this same client with the new password. A
        // password from an older billing system stops working too.
        $client->forceFill(['password' => $request->input('password'), 'has_password' => true, 'remember_token' => Str::random(60)])->save();
        $request->session()->regenerate();

        // Passkeys, connected sign-ins and chat apps do not end with the sessions. When the password
        // is changed they are removed unless the client unticks the box; a first password is added
        // next to the connected account the client signs in with, so there they stay unless asked.
        $removed = $request->boolean('remove_other_sign_ins', $hadPassword) ? $client->removeOtherSignIns('own password changed') : 0;

        return back()->with('status', $removed > 0
            ? __('Password saved. Passkeys, connected accounts and chat apps were removed from your account.')
            : __('Password saved.'));
    }

    /**
     * Email a code that confirms an account change, for clients without a password.
     */
    public function sendCode(Request $request, EmailCode $codes): RedirectResponse
    {
        $client = $request->user('web');

        if ($client->has_password) {
            return back();
        }

        if ($codes->locked($client)) {
            return back()->with('error', EmailCode::lockedMessage());
        }

        return $codes->send($client, EmailCode::CONFIRM)
            ? back()->with('status', __('We sent a code to :email. It works for 10 minutes.', ['email' => $client->email]))
            : back()->with('error', __('Please wait a minute before asking for a new code.'));
    }

    /**
     * Tell the old address about the change, so the owner hears about it even when someone else
     * changed it.
     */
    private function tellOldAddress(TemplateMailer $mailer, Client $client, string $oldEmail): void
    {
        $locale = Locales::forClient($client);
        $replace = ['name' => $client->first_name, 'company' => (string) setting('company.name'), 'old' => $oldEmail, 'new' => $client->email];

        $mailer->sendText($oldEmail, $client->name, __('Your email address was changed', [], $locale), implode("\n\n", [
            __('Hi :name,', $replace, $locale),
            __('The email address of your :company account was changed from :old to :new.', $replace, $locale),
            __('If you did not make this change, contact us right away: someone else may be using your account.', [], $locale),
        ]));
    }
}
