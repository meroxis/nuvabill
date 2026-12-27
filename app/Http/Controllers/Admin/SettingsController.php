<?php

namespace App\Http\Controllers\Admin;

use App\Billing\LateFees;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Support\Activity;
use App\Support\BrandIcon;
use App\Support\Locales;
use App\Support\Settings;
use App\Support\SettingsMenu;
use App\Support\Themes;
use App\Support\WhiteLabel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class SettingsController extends Controller
{
    /**
     * The currencies a site can bill in: current ISO 4217 codes. Amounts are stored with two decimal
     * places in every currency, and each payment gateway only takes the currencies it charges correctly
     * (see supportsCurrency); IQD shows whole units unless an amount has a fraction (see Money::format).
     *
     * @var list<string>
     */
    public const CURRENCIES = [
        'AED', 'AFN', 'ALL', 'AMD', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM',
        'BBD', 'BDT', 'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BRL', 'BSD', 'BTN',
        'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC',
        'CUP', 'CVE', 'CZK', 'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB',
        'EUR', 'FJD', 'FKP', 'GBP', 'GEL', 'GHS', 'GIP', 'GMD', 'GNF', 'GTQ',
        'GYD', 'HKD', 'HNL', 'HTG', 'HUF', 'IDR', 'ILS', 'INR', 'IQD', 'IRR',
        'ISK', 'JMD', 'JOD', 'JPY', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KRW',
        'KWD', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD',
        'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK',
        'MXN', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR',
        'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD',
        'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD', 'SHP', 'SLE',
        'SOS', 'SRD', 'SSP', 'STN', 'SVC', 'SYP', 'SZL', 'THB', 'TJS', 'TMT',
        'TND', 'TOP', 'TRY', 'TTD', 'TWD', 'TZS', 'UAH', 'UGX', 'USD', 'UYU',
        'UZS', 'VED', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XCD', 'XCG', 'XOF',
        'XPF', 'YER', 'ZAR', 'ZMW', 'ZWG',
    ];

    /**
     * Every settings page in its group. On phones this is where Settings starts.
     */
    public function index(Request $request): View
    {
        $admin = $request->user('admin');
        abort_unless($admin->hasPermission('settings.manage') || $admin->hasPermission('staff.manage'), 403);

        return view('admin.settings.index', ['cards' => SettingsMenu::cards($admin)]);
    }

    public function edit(Themes $themes): View
    {
        return view('admin.settings.general', [
            'settings' => app(Settings::class)->all(),
            'currencies' => array_combine(self::CURRENCIES, self::CURRENCIES),
            'themes' => $themes->all()->map(fn (array $theme): string => $theme['name'])->all(),
            'languages' => collect(Locales::ALL)->map(function (array $locale, string $code): string {
                $name = Locales::displayName($code);

                return mb_strtolower($name) === mb_strtolower($locale['native']) ? $locale['native'] : "{$locale['native']} · {$name}";
            })->all(),
            'icon' => ['own' => BrandIcon::name() !== null, 'url' => BrandIcon::url(), 'licensed' => app(WhiteLabel::class)->isActive()],
            // An automation that adds fees too, so staff do not set up both by mistake.
            'feeAutomation' => Automation::query()->where('is_active', true)->get()
                ->first(fn (Automation $automation): bool => collect($automation->steps)->contains('type', 'add_fee')),
            'cronCommand' => '* * * * * cd '.base_path().' && '.PHP_BINARY.' artisan schedule:run >> /dev/null 2>&1',
        ]);
    }

    public function update(Request $request, Settings $settings, Themes $themes): RedirectResponse
    {
        $data = $request->validate([
            'company_name' => ['required', 'string', 'max:120'],
            'company_email' => ['required', 'email', 'max:190'],
            'company_phone' => ['nullable', 'string', 'max:60'],
            'company_address' => ['nullable', 'string', 'max:1000'],
            'currency' => ['required', Rule::in(self::CURRENCIES)],
            'invoice_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9_\-\/]*$/'],
            'credit_note_prefix' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9_\-\/]*$/'],
            'renewal_days_before' => ['required', 'integer', 'between:0,60'],
            'payment_terms_days' => ['required', 'integer', 'between:0,90'],
            'plan_changes' => ['boolean'],
            'resource_changes' => ['boolean'],
            'cancellations' => ['boolean'],
            'downgrade' => ['nullable', Rule::in(['credit', 'renewal'])],
            'panel_console' => ['boolean'],
            'panel_live_seconds' => ['nullable', 'integer', 'between:5,60'],
            'panel_change_emails' => ['boolean'],
            'automation_enabled' => ['boolean'],
            'reminder_days' => ['nullable', 'string', 'max:40', 'regex:/^[\d,\s]*$/'],
            'suspend_days' => ['required', 'integer', 'between:0,90'],
            'terminate_days' => ['required', 'integer', 'between:0,365'],
            'cancel_unpaid_days' => ['nullable', 'integer', 'between:0,365'],
            'late_fee' => ['nullable', Rule::in(LateFees::KINDS)],
            'late_fee_amount' => ['nullable', 'required_if:late_fee,percent,fixed', 'numeric', 'decimal:0,2', 'min:0.01', $request->input('late_fee') === 'percent' ? 'max:100' : 'max:100000'],
            'late_fee_days' => ['nullable', 'required_if:late_fee,percent,fixed', 'integer', 'between:1,90'],
            'accent' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'theme' => ['required', Rule::in($themes->all()->keys()->all())],
            'terms_url' => ['nullable', 'url', 'max:255'],
            'privacy_url' => ['nullable', 'url', 'max:255'],
            'locale_default' => ['required', Rule::in(array_keys(Locales::ALL))],
            'locale_enabled' => ['nullable', 'array'],
            'locale_enabled.*' => [Rule::in(array_keys(Locales::ALL))],
        ]);

        $settings->setMany([
            'company.name' => $data['company_name'],
            'company.email' => $data['company_email'],
            'company.phone' => $data['company_phone'] ?? '',
            'company.address' => $data['company_address'] ?? '',
            'billing.currency' => $data['currency'],
            'billing.invoice_prefix' => $data['invoice_prefix'] ?? '',
            'billing.credit_note_prefix' => $request->has('credit_note_prefix') ? (($data['credit_note_prefix'] ?? '') ?: 'CN-') : setting('billing.credit_note_prefix'),
            'billing.renewal_days_before' => (int) $data['renewal_days_before'],
            'billing.payment_terms_days' => (int) $data['payment_terms_days'],
            'billing.plan_changes' => (bool) ($data['plan_changes'] ?? false),
            // The form always sends these; a request without them keeps the saved choice.
            'billing.resource_changes' => $request->has('resource_changes') ? $request->boolean('resource_changes') : (bool) setting('billing.resource_changes'),
            'billing.cancellations' => $request->has('cancellations') ? $request->boolean('cancellations') : (bool) setting('billing.cancellations'),
            'billing.downgrade' => $data['downgrade'] ?? setting('billing.downgrade'),
            'services.panel_console' => $request->has('panel_console') ? $request->boolean('panel_console') : (bool) setting('services.panel_console'),
            'services.panel_live_seconds' => (int) ($data['panel_live_seconds'] ?? setting('services.panel_live_seconds')),
            'services.panel_change_emails' => $request->has('panel_change_emails') ? $request->boolean('panel_change_emails') : (bool) setting('services.panel_change_emails'),
            'automation.enabled' => $request->boolean('automation_enabled'),
            'automation.reminder_days' => collect(explode(',', (string) ($data['reminder_days'] ?? '')))
                ->map(fn (string $day): int => (int) trim($day))
                ->filter(fn (int $day): bool => $day > 0)
                ->unique()->sort()->values()->all(),
            'automation.suspend_days' => (int) $data['suspend_days'],
            'automation.terminate_days' => (int) $data['terminate_days'],
            'orders.cancel_unpaid_days' => (int) ($data['cancel_unpaid_days'] ?? setting('orders.cancel_unpaid_days')),
            ...$this->lateFeeSettings($data),
            'branding.accent' => strtoupper($data['accent']),
            'theme.active' => $data['theme'],
            'orders.accept_terms_url' => $data['terms_url'] ?? '',
            'company.privacy_url' => $data['privacy_url'] ?? '',
            'locale.default' => $data['locale_default'],
            'locale.enabled' => array_values(array_unique([$data['locale_default'], ...($data['locale_enabled'] ?? [])])),
        ]);

        Activity::log('settings.updated', 'System settings changed');

        return back()->with('status', __('Settings saved.'));
    }

    /**
     * The late fee settings to save. A request without them keeps the saved choice. Turning fees on
     * starts with invoices due from today, so invoices that are late already stay as they are.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function lateFeeSettings(array $data): array
    {
        $kind = $data['late_fee'] ?? null;

        if ($kind === null) {
            return [];
        }

        return [
            'billing.late_fee' => $kind,
            'billing.late_fee_amount' => (string) ($data['late_fee_amount'] ?? setting('billing.late_fee_amount')),
            'billing.late_fee_days' => (int) ($data['late_fee_days'] ?? setting('billing.late_fee_days')),
            'billing.late_fee_from' => match (true) {
                $kind === 'off' => null,
                setting('billing.late_fee') === 'off' || blank(setting('billing.late_fee_from')) => today()->toDateString(),
                default => setting('billing.late_fee_from'),
            },
        ];
    }

    public function updateMail(Request $request, Settings $settings): RedirectResponse
    {
        $data = $request->validate([
            'mailer' => ['required', Rule::in(['smtp', 'sendmail', 'log'])],
            'host' => ['nullable', 'required_if:mailer,smtp', 'string', 'max:190'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'username' => ['nullable', 'string', 'max:190'],
            'password' => ['nullable', 'string', 'max:190'],
            'encryption' => ['nullable', Rule::in(['tls', 'ssl', 'none'])],
            'from_address' => ['required', 'email', 'max:190'],
            'from_name' => ['required', 'string', 'max:120'],
        ]);

        $values = [
            'mail.mailer' => $data['mailer'],
            'mail.host' => $data['host'] ?? '',
            'mail.port' => (int) ($data['port'] ?? 587),
            'mail.username' => $data['username'] ?? '',
            'mail.encryption' => $data['encryption'] ?? 'tls',
            'mail.from_address' => $data['from_address'],
            'mail.from_name' => $data['from_name'],
        ];

        // The saved password only ever goes to the mail server it was entered for.
        $serverChanged = mb_strtolower(trim((string) $settings->get('mail.host'))) !== mb_strtolower(trim($values['mail.host']))
            || (int) $settings->get('mail.port') !== $values['mail.port'];

        if (filled($data['password'] ?? null)) {
            $values['mail.password'] = $data['password'];
        } elseif ($serverChanged && filled($settings->get('mail.password'))) {
            if ($data['mailer'] === 'smtp') {
                return back()->withInput($request->except('password'))->withErrors(['password' => __('Enter the password again, because the mail server changed.')]);
            }

            $values['mail.password'] = '';
        }

        $settings->setMany($values);
        Activity::log('settings.mail', 'Email sending settings changed');

        return back()->with('status', __('Email settings saved. Send a test email to check them.'));
    }

    public function testMail(Request $request): RedirectResponse
    {
        $admin = $request->user('admin');

        try {
            Mail::raw(__('This is a test email from :company. Your email settings work.', ['company' => setting('company.name')]), function ($message) use ($admin): void {
                $message->to($admin->email, $admin->name)->subject(__('Test email from :product', ['product' => 'Nuvabill']));
            });
        } catch (Throwable $exception) {
            return back()->with('error', __('The test email failed: :error', ['error' => $exception->getMessage()]));
        }

        return back()->with('status', __('Test email sent to :email. If it does not arrive, check the spam folder.', ['email' => $admin->email]));
    }
}
