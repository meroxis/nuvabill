<?php

namespace App\Http\Controllers\Admin;

use App\Auth\EmailConfirmation;
use App\Billing\Wallet;
use App\Enums\ClientStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClientRequest;
use App\Mail\TemplateMailer;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Support\Activity;
use App\Support\ClientPrivacy;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

class ClientController extends Controller
{
    public function index(Request $request): View
    {
        $status = ClientStatus::tryFrom((string) $request->query('status'));

        $clients = Client::query()
            ->search($request->query('q'))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->withCount(['services as active_services_count' => fn ($query) => $query->where('status', 'active')])
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.clients.index', [
            'clients' => $clients,
            'status' => $status,
            'search' => (string) $request->query('q'),
        ]);
    }

    public function create(): View
    {
        return view('admin.clients.form', ['client' => new Client(['status' => ClientStatus::Active])]);
    }

    public function store(ClientRequest $request, TemplateMailer $mailer): RedirectResponse
    {
        $data = $request->safe()->except(['password', 'send_welcome']);
        $data['tags'] = Client::cleanTags($data['tags'] ?? null);

        $client = Client::create($data + [
            'password' => $request->filled('password') ? $request->input('password') : Str::password(24),
            'currency' => setting('billing.currency'),
        ]);

        Activity::log('client.created', "Client #{$client->id} {$client->name} created", $client);

        if ($request->boolean('send_welcome')) {
            $mailer->send('client.welcome', $client, ['login_url' => route('client.login'), 'reset_url' => route('client.password.request')]);
        }

        return redirect()->route('admin.clients.show', $client)->with('status', __('Client created.'));
    }

    public function show(Request $request, Client $client): View
    {
        // Invoices, payments and the wallet are billing data: only staff who may see billing get them.
        $canBilling = (bool) $request->user('admin')?->hasPermission('billing.view');

        $client->load([
            'contacts' => fn ($query) => $query->orderBy('name'),
            'services' => fn ($query) => $query->with('product')->latest('id'),
            'tickets' => fn ($query) => $query->with('department')->latest('updated_at')->limit(5),
            ...($canBilling ? [
                'invoices' => fn ($query) => $query->latest('id')->limit(10),
                'transactions' => fn ($query) => $query->latest('paid_at')->limit(10),
            ] : []),
        ]);

        return view('admin.clients.show', [
            'client' => $client,
            'unpaid' => $canBilling ? $client->unpaidInvoicesTotal() : null,
            // Payments, wallet changes and card failures are logged here too, with their amounts.
            'activity' => ActivityLog::query()->where('client_id', $client->id)->unless($canBilling, fn ($query) => $query->withoutBilling())->with('actor')->latest('id')->limit(10)->get(),
            'walletEntries' => $canBilling ? $client->creditTransactions()->with('admin')->latest('id')->limit(6)->get() : collect(),
            'privacyBlockers' => app(ClientPrivacy::class)->blockers($client),
        ]);
    }

    /**
     * Add money to a client's wallet, or take it away with a negative amount.
     */
    public function wallet(Request $request, Client $client, Wallet $wallet): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'not_in:0', 'min:-1000000', 'max:1000000'],
            'reason' => ['required', 'string', 'max:190'],
        ]);

        $amount = Money::toMinor($data['amount']);

        try {
            $wallet->change($client, $amount, $data['reason'], admin: $request->user('admin'));
        } catch (RuntimeException $exception) {
            return back()->withErrors(['amount' => $this->refusalMessage($exception)])->withInput();
        }

        Activity::log('wallet.changed', (($amount > 0 ? 'Added ' : 'Removed ').money(abs($amount), $client->currency))." (wallet): {$data['reason']}", $client, $client);

        return back()->with('status', __('Wallet updated. New balance: :amount', ['amount' => money($client->credit, $client->currency)]));
    }

    public function edit(Client $client): View
    {
        return view('admin.clients.form', ['client' => $client]);
    }

    public function update(ClientRequest $request, Client $client): RedirectResponse
    {
        $data = $request->safe()->except(['password', 'send_welcome']);
        $data['tags'] = Client::cleanTags($data['tags'] ?? null);

        $newPassword = $request->filled('password');

        if ($newPassword) {
            $data['password'] = $request->input('password');
        }

        $client->fill($data);

        // A password set by staff is a reset of the client's sign-in: remember-me logins end (other
        // sessions end through auth.session), and the client now has a password to sign in with.
        if ($newPassword) {
            $client->forceFill(['has_password' => true, 'remember_token' => Str::random(60)]);
        }

        $emailChanged = $client->isDirty('email');
        $client->save();

        if ($emailChanged && EmailConfirmation::isWaiting($client)) {
            app(EmailConfirmation::class)->send($client);
        }

        Activity::log('client.updated', "Client #{$client->id} {$client->name} updated", $client);

        // So passkeys, connected sign-ins and chat apps stop working too, as after the client's own reset.
        $removed = $newPassword ? $client->removeOtherSignIns('password set by staff') : 0;

        return redirect()->route('admin.clients.show', $client)->with('status', $removed > 0
            ? __('Client saved. The new password also removed their passkeys, connected accounts and chat apps.')
            : __('Client saved.'));
    }

    /**
     * Let a new client in who cannot get or open the confirmation email. The address itself stays
     * unconfirmed, because nobody showed that it is theirs.
     */
    public function skipEmailConfirmation(Client $client): RedirectResponse
    {
        $client->forceFill(['must_confirm_email' => false])->save();
        Activity::log('client.email_confirmation_skipped', "Client #{$client->id} {$client->name} does not have to confirm their email address anymore", $client);

        return back()->with('status', __('This client can use their account without confirming their email address.'));
    }

    /**
     * For clients who lost their phone: they sign in with the password only and can set up two-factor again.
     */
    public function resetTwoFactor(Client $client): RedirectResponse
    {
        $client->forceFill([
            'two_factor_method' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        Activity::log('client.two_factor_reset', "Two-factor sign-in turned off for client #{$client->id} {$client->name} by staff", $client);

        return back()->with('status', __('Two-factor sign-in is off for this client.'));
    }
}
