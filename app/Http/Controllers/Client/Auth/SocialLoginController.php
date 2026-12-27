<?php

namespace App\Http\Controllers\Client\Auth;

use App\Auth\EmailConfirmation;
use App\Auth\Social\Provider;
use App\Auth\Social\SocialLogin;
use App\Auth\Social\SocialUser;
use App\Billing\Affiliates;
use App\Enums\ClientStatus;
use App\Events\ClientRegistered;
use App\Http\Controllers\Controller;
use App\Mail\TemplateMailer;
use App\Models\Client;
use App\Models\SocialAccount;
use App\Security\OwnerCheck;
use App\Security\SignInLimiter;
use App\Support\Activity;
use App\Support\Locales;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sign in or create an account with Google, GitHub or Facebook, and connect those
 * accounts from the Account page.
 *
 * An existing account is only signed in by email when both sides proved they own that email: the
 * provider says it is verified, and the account confirmed it before (a password reset link, a
 * provider sign-up, or connecting a provider with the same verified email). Anyone can sign up
 * with someone else's address, so an unconfirmed account is never handed to the provider's user.
 * The account must also have exactly the provider's address: the database finds other spellings
 * of an address too, and those never decide whose account it is.
 */
class SocialLoginController extends Controller
{
    /**
     * "Continue with Google" on the sign-in and sign-up pages. Signed-in clients connect a provider
     * from their Account page instead, see connect().
     */
    public function redirect(Request $request, string $provider, SocialLogin $social): RedirectResponse
    {
        $driver = $social->provider($provider) ?? abort(404);

        if ($request->user('web') !== null) {
            return redirect()->to(route('client.account.edit').'#connected-accounts');
        }

        LoginController::rememberReturnPath($request);

        return $this->start($request, $driver, null);
    }

    /**
     * Connect a provider to the signed-in client. It becomes a way to sign in that outlasts a new
     * password, so the client first proves it is them (the password, or an emailed code): a stolen
     * session alone cannot add a way back in.
     */
    public function connect(Request $request, string $provider, SocialLogin $social, OwnerCheck $owner): RedirectResponse
    {
        $driver = $social->provider($provider) ?? abort(404);
        $client = $request->user('web');

        $owner->confirm($request, $client, 'connect_');

        return $this->start($request, $driver, $client);
    }

    public function callback(Request $request, string $provider, SocialLogin $social, TemplateMailer $mailer): RedirectResponse
    {
        $driver = $social->provider($provider) ?? abort(404);
        $pending = $request->session()->pull('social_login');
        $current = $request->user('web');
        $state = $request->query('state');

        if (! is_array($pending) || $pending['provider'] !== $provider || ! is_string($state) || ! hash_equals($pending['state'], $state) || $pending['client_id'] !== $current?->id) {
            return $this->failed($request, __('The sign-in link expired. Please try again.'));
        }

        if (! is_string($request->query('code')) || $request->query('code') === '') {
            return $this->failed($request, __('Sign-in with :provider was cancelled.', ['provider' => $driver->name()]));
        }

        try {
            $user = $driver->user($request->query('code'), $pending['verifier']);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failed($request, __(':provider did not confirm the sign-in. Please try again.', ['provider' => $driver->name()]));
        }

        $account = SocialAccount::query()->where('provider', $provider)->where('provider_user_id', $user->id)->first();

        if ($current !== null) {
            return $this->finishConnect($current, $account, $driver, $user);
        }

        if ($account !== null) {
            return $this->signIn($request, $account->client, $account, $driver);
        }

        if ($user->email === null) {
            return $this->failed($request, __(':provider did not share a confirmed email address. Create an account with a password instead.', ['provider' => $driver->name()]));
        }

        // MySQL and MariaDB also find "raz@example.com" for "ráz@example.com", and older SQLite sites
        // may still have one address in two letter cases. Only an account with exactly this address,
        // in any letter case, belongs to the provider's user; a confirmed one wins.
        $found = Client::query()
            ->where(fn (Builder $query) => $query->where('email', $user->email)->orWhereRaw('LOWER(email) = ?', [$user->email]))
            ->orderByRaw('email_verified_at IS NULL')
            ->orderBy('id')
            ->get();
        $client = $found->first(fn (Client $candidate): bool => SignInLimiter::sameEmail($user->email, (string) $candidate->email));

        // Another spelling is never signed in, and the database takes no second account for it either.
        if ($found->isNotEmpty() && ($client === null || ! $user->emailVerified || $client->email_verified_at === null)) {
            return $this->failed($request, __('An account with this email already exists. Sign in with your password, then connect :provider on your Account page.', ['provider' => $driver->name()]));
        }

        if ($client !== null) {
            return $this->signIn($request, $client, $this->linkAfterEmailMatch($client, $driver, $user), $driver);
        }

        $client = $this->register($user, $mailer, $driver);

        return $this->signIn($request, $client, $this->link($client, $driver, $user), $driver, isNew: true);
    }

    /**
     * Disconnect a provider from the signed-in client.
     */
    public function destroy(Request $request, string $provider): RedirectResponse
    {
        $client = $request->user('web');

        if (! $client->has_password && $client->socialAccounts()->where('provider', '!=', $provider)->doesntExist()) {
            return back()->with('error', __('Set a password first, so you can still sign in.'));
        }

        $client->socialAccounts()->where('provider', $provider)->delete();
        Activity::log('client.social_disconnected', "{$client->name} disconnected {$provider} sign-in", $client, $client, $client);

        return back()->with('status', __('Disconnected. You can connect it again at any time.'));
    }

    /**
     * Send the browser to the provider. $client is the signed-in client when connecting, so the
     * callback only links the provider to that same client.
     */
    private function start(Request $request, Provider $driver, ?Client $client): RedirectResponse
    {
        $state = Str::random(40);
        $verifier = Str::random(64);

        $request->session()->put('social_login', [
            'provider' => $driver->slug(),
            'state' => $state,
            'verifier' => $verifier,
            'client_id' => $client?->id,
        ]);

        return redirect()->away($driver->authorizeUrl($state, $verifier));
    }

    private function finishConnect(Client $client, ?SocialAccount $account, Provider $driver, SocialUser $user): RedirectResponse
    {
        if ($account !== null && $account->client_id !== $client->id) {
            return redirect()->route('client.account.edit')->with('error', __('This :provider account is already connected to another client account.', ['provider' => $driver->name()]));
        }

        $this->link($client, $driver, $user);

        // The provider confirmed the same email the account uses, so the account's email is confirmed too.
        if ($client->email_verified_at === null && $user->emailVerified && $user->email === Str::lower($client->email)) {
            $client->forceFill(['email_verified_at' => now()])->save();
        }

        Activity::log('client.social_connected', "{$client->name} connected {$driver->name()} sign-in", $client, $client, $client);

        return redirect()->route('client.account.edit')->with('status', __(':provider is connected. You can now sign in with it.', ['provider' => $driver->name()]));
    }

    private function link(Client $client, Provider $driver, SocialUser $user): SocialAccount
    {
        return $client->socialAccounts()->updateOrCreate(
            ['provider' => $driver->slug()],
            ['provider_user_id' => $user->id, 'email' => $user->email],
        );
    }

    /**
     * Connect the provider after a sign-in by email. The two-factor code is only asked after this
     * step. So nothing is connected here for a client with two-factor sign-in, and another account
     * of this provider that the client connected before is never replaced here: both take the
     * Account page and the password.
     */
    private function linkAfterEmailMatch(Client $client, Provider $driver, SocialUser $user): ?SocialAccount
    {
        if ($client->hasTwoFactorEnabled() || $client->socialAccounts()->where('provider', $driver->slug())->exists()) {
            return null;
        }

        return $this->link($client, $driver, $user);
    }

    private function register(SocialUser $user, TemplateMailer $mailer, Provider $driver): Client
    {
        $client = Client::create([
            'first_name' => Str::limit($user->firstName ?: Str::before((string) $user->email, '@'), 100, ''),
            'last_name' => Str::limit($user->lastName, 100, ''),
            'email' => $user->email,
            'password' => Str::random(40),
            'currency' => setting('billing.currency'),
            'status' => ClientStatus::Active,
        ]);

        $client->forceFill(['has_password' => false, 'email_verified_at' => $user->emailVerified ? now() : null, 'language' => Locales::toSave()])->save();

        Activity::log('client.registered', "{$client->name} created an account with {$driver->name()}", $client, $client, $client);
        app(Affiliates::class)->recordReferral($client, request()->cookie(Affiliates::COOKIE));
        $mailer->send('client.welcome', $client, ['login_url' => route('client.login'), 'reset_url' => route('client.password.request')]);
        app(EmailConfirmation::class)->begin($client);
        ClientRegistered::dispatch($client);

        return $client;
    }

    private function signIn(Request $request, Client $client, ?SocialAccount $account, Provider $driver, bool $isNew = false): RedirectResponse
    {
        if ($client->status === ClientStatus::Closed) {
            return $this->failed($request, __('This account is closed. Contact support if you need help.'));
        }

        $account?->forceFill(['last_used_at' => now()])->save();

        if ($isNew) {
            return LoginController::completeLogin($request, $client, false, 'with '.$driver->name(), route('client.account.edit'))
                ->with('status', __('Welcome! Please add your country and address on your Account page. They appear on your invoices.'));
        }

        // Clients with two-factor sign-in still enter their code after Google, GitHub or Facebook.
        return LoginController::signIn($request, $client, false, 'with '.$driver->name());
    }

    private function failed(Request $request, string $message): RedirectResponse
    {
        return redirect()->route($request->user('web') ? 'client.account.edit' : 'client.login')->with('error', $message);
    }
}
