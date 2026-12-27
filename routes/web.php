<?php

use App\Auth\Social\SocialLogin;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\Client\AccountController;
use App\Http\Controllers\Client\AffiliateController;
use App\Http\Controllers\Client\Auth\LoginController;
use App\Http\Controllers\Client\Auth\PasskeyLoginController;
use App\Http\Controllers\Client\Auth\PasswordResetController;
use App\Http\Controllers\Client\Auth\RegisterController;
use App\Http\Controllers\Client\Auth\SocialLoginController;
use App\Http\Controllers\Client\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Client\CancellationController;
use App\Http\Controllers\Client\ContactController;
use App\Http\Controllers\Client\DashboardController;
use App\Http\Controllers\Client\DomainController;
use App\Http\Controllers\Client\EmailConfirmationController;
use App\Http\Controllers\Client\InvoiceController;
use App\Http\Controllers\Client\PasskeyController;
use App\Http\Controllers\Client\PaymentController;
use App\Http\Controllers\Client\PaymentMethodController;
use App\Http\Controllers\Client\PlanChangeController;
use App\Http\Controllers\Client\PrivacyController;
use App\Http\Controllers\Client\QuoteController;
use App\Http\Controllers\Client\ResourceChangeController;
use App\Http\Controllers\Client\ServiceConsoleController;
use App\Http\Controllers\Client\ServiceController;
use App\Http\Controllers\Client\ServicePanelController;
use App\Http\Controllers\Client\TicketController;
use App\Http\Controllers\Client\TwoFactorController;
use App\Http\Controllers\Client\WalletController;
use App\Http\Controllers\HomePageController;
use App\Http\Controllers\KnowledgebaseController;
use App\Http\Controllers\LanguageController;
use App\Http\Controllers\NetworkStatusController;
use App\Http\Controllers\PreviewController;
use App\Http\Controllers\Store\CartController;
use App\Http\Controllers\Store\CheckoutController;
use App\Http\Controllers\Store\DomainSearchController;
use App\Http\Controllers\Store\QuickOrderController;
use App\Http\Controllers\Store\StoreController;
use App\Http\Controllers\WhatsAppConnectController;
use App\Http\Middleware\ApplyCouponFromLink;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TrackAffiliateLink;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
|--------------------------------------------------------------------------
| Store (public)
|--------------------------------------------------------------------------
*/

// The store, or a website from an add-on such as the Website Builder with the store at /store.
HomePageController::routes();
Route::get('store/{group}', [StoreController::class, 'group'])->name('store.group');
Route::get('store/{group}/{product}', [StoreController::class, 'product'])->name('store.product')->scopeBindings();

Route::get('domains', DomainSearchController::class)->middleware('throttle:30,1')->name('store.domains');

Route::get('cart', [CartController::class, 'show'])->name('cart.show');
Route::post('cart', [CartController::class, 'store'])->middleware('throttle:30,1')->name('cart.store');
Route::post('cart/domains', [CartController::class, 'storeDomain'])->middleware('throttle:30,1')->name('cart.domains.store');
Route::post('cart/coupon', [CartController::class, 'coupon'])->middleware('throttle:15,1')->name('cart.coupon');
Route::delete('cart/{index}', [CartController::class, 'destroy'])->whereNumber('index')->name('cart.destroy');

Route::post('language', [LanguageController::class, 'client'])->middleware('throttle:30,1')->name('language.update');

// WhatsApp connect page. It only works on the Nuvabill store, where Meta's app keys are set.
Route::get('connect/whatsapp', [WhatsAppConnectController::class, 'show'])->name('connect.whatsapp');
Route::get('connect/whatsapp/status', [WhatsAppConnectController::class, 'status'])->middleware('throttle:60,1')->name('connect.whatsapp.status');
Route::post('connect/whatsapp/exchange', [WhatsAppConnectController::class, 'exchange'])->middleware('throttle:10,1')->name('connect.whatsapp.exchange');

Route::get('preview/stop', [PreviewController::class, 'stop'])->name('preview.stop');
Route::get('preview/{kind}/{slug}', [PreviewController::class, 'start'])->whereIn('kind', ['theme', 'orderform'])->where('slug', '[a-z0-9][a-z0-9_-]*')->name('preview.start');

Route::get('store-api/domains', [QuickOrderController::class, 'domains'])->middleware('throttle:30,1')->name('store.api.domains');
Route::post('store-api/quote', [QuickOrderController::class, 'quote'])->middleware('throttle:120,1')->name('store.api.quote');
// A guest who orders also creates an account: 5 a minute like the sign-up form (10 when signed in).
Route::post('order', [QuickOrderController::class, 'store'])->middleware(['throttle:5|10,1', 'auth.session', 'client.active', 'client.two-factor', 'captcha:checkout'])->name('order.store');

Route::get('checkout', [CheckoutController::class, 'show'])->name('checkout.show');
// At most 10 orders a minute for each client, like the order form above.
Route::post('checkout', [CheckoutController::class, 'store'])->middleware(['auth:web', 'auth.session', 'client.active', 'client.two-factor', 'throttle:10,1', 'captcha:checkout'])->name('checkout.store');

/*
|--------------------------------------------------------------------------
| Knowledge base, announcements and network status (public)
|--------------------------------------------------------------------------
*/

Route::where(['category' => '[a-z0-9-]+', 'article' => '[a-z0-9-]+', 'announcement' => '[a-z0-9-]+'])->group(function (): void {
    Route::get('knowledgebase', [KnowledgebaseController::class, 'index'])->middleware('throttle:60,1')->name('kb.index');
    Route::get('knowledgebase/suggest', [KnowledgebaseController::class, 'suggest'])->middleware('throttle:60,1')->name('kb.suggest');
    Route::get('knowledgebase/{category}', [KnowledgebaseController::class, 'category'])->name('kb.category');
    Route::get('knowledgebase/{category}/{article}', [KnowledgebaseController::class, 'article'])->name('kb.article');
    Route::post('knowledgebase/{category}/{article}/vote', [KnowledgebaseController::class, 'vote'])->middleware('throttle:10,1')->name('kb.vote');

    Route::get('announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
    // Shared caches may keep the feed, so it has no session or cookies; its language comes from ?lang only.
    Route::get('announcements/feed', [AnnouncementController::class, 'feed'])
        ->withoutMiddleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, SetLocale::class, ApplyCouponFromLink::class, TrackAffiliateLink::class])
        ->name('announcements.feed');
    Route::get('announcements/{announcement}', [AnnouncementController::class, 'show'])->name('announcements.show');
});

Route::get('network-status', NetworkStatusController::class)->name('network.status');

// Old WHMCS addresses, so links on other sites keep working after a move.
Route::permanentRedirect('knowledgebase.php', '/knowledgebase');
Route::permanentRedirect('announcements.php', '/announcements');
Route::permanentRedirect('serverstatus.php', '/network-status');

/*
|--------------------------------------------------------------------------
| Client sign in
|--------------------------------------------------------------------------
*/

Route::middleware('guest:web')->group(function (): void {
    Route::get('login', [LoginController::class, 'create'])->name('client.login');
    Route::post('login', [LoginController::class, 'store'])->middleware(['throttle:10,1', 'captcha:client_login']);
    Route::get('two-factor', [TwoFactorChallengeController::class, 'create'])->name('client.two-factor.challenge');
    Route::post('two-factor', [TwoFactorChallengeController::class, 'store'])->middleware('throttle:6,1');
    Route::post('two-factor/resend', [TwoFactorChallengeController::class, 'resend'])->middleware('throttle:3,1')->name('client.two-factor.resend');
    Route::post('passkey/options', [PasskeyLoginController::class, 'options'])->middleware('throttle:20,1')->name('client.passkey.options');
    Route::post('passkey', [PasskeyLoginController::class, 'store'])->middleware('throttle:10,1')->name('client.passkey.login');
    Route::get('register', [RegisterController::class, 'create'])->name('client.register');
    Route::post('register', [RegisterController::class, 'store'])->middleware(['throttle:5,1', 'captcha:client_register']);
    Route::get('forgot-password', [PasswordResetController::class, 'request'])->name('client.password.request');
    Route::post('forgot-password', [PasswordResetController::class, 'email'])->middleware(['throttle:5,1', 'captcha:password_reset'])->name('client.password.email');
    Route::get('reset-password/{token}', [PasswordResetController::class, 'edit'])->name('client.password.reset');
    Route::post('reset-password', [PasswordResetController::class, 'update'])->name('client.password.update');
});

Route::post('logout', [LoginController::class, 'destroy'])->middleware('auth:web')->name('client.logout');

// auth.session: a session that a new password ended cannot finish connecting a provider here.
// It does nothing for guests.
Route::middleware(['throttle:20,1', 'auth.session'])->whereIn('provider', array_keys(SocialLogin::PROVIDERS))->group(function (): void {
    Route::get('auth/{provider}/redirect', [SocialLoginController::class, 'redirect'])->name('client.social.redirect');
    Route::get('auth/{provider}/callback', [SocialLoginController::class, 'callback'])->name('client.social.callback');
});

/*
|--------------------------------------------------------------------------
| Client area
|--------------------------------------------------------------------------
*/

// Confirming a new account's email address (App\Auth\EmailConfirmation).
Route::middleware(['auth:web', 'auth.session', 'client.active'])->prefix('client/confirm-email')->name('client.email.')->group(function (): void {
    Route::get('/', [EmailConfirmationController::class, 'show'])->name('notice');
    Route::post('/', [EmailConfirmationController::class, 'send'])->middleware('throttle:3,1')->name('send');
    Route::get('{id}/{hash}', [EmailConfirmationController::class, 'verify'])->whereNumber('id')->where('hash', '[a-f0-9]{64}')->middleware('throttle:10,1')->name('verify');
});

// auth.session: a new password signs out every other session of that client.
Route::middleware(['auth:web', 'auth.session', 'client.active', 'client.two-factor', 'client.email-confirmed'])->prefix('client')->name('client.')->group(function (): void {
    Route::get('/', DashboardController::class)->name('dashboard');

    Route::get('services', [ServiceController::class, 'index'])->name('services.index');
    Route::get('services/{service}', [ServiceController::class, 'show'])->name('services.show');
    // Each click makes a new one-time panel link, so clicks are limited.
    Route::post('services/{service}/login', [ServiceController::class, 'login'])->middleware('throttle:10,1')->name('services.login');
    Route::get('services/{service}/change-plan', [PlanChangeController::class, 'show'])->name('services.change-plan');
    Route::post('services/{service}/change-plan', [PlanChangeController::class, 'store'])->middleware('throttle:10,1')->name('services.change-plan.store');
    Route::delete('services/{service}/change-plan', [PlanChangeController::class, 'destroy'])->name('services.change-plan.destroy');
    Route::get('services/{service}/cancel', [CancellationController::class, 'show'])->name('services.cancel');
    Route::post('services/{service}/cancel', [CancellationController::class, 'store'])->middleware('throttle:10,1')->name('services.cancel.store');
    Route::delete('services/{service}/cancel', [CancellationController::class, 'destroy'])->middleware('throttle:10,1')->name('services.cancel.destroy');
    Route::post('services/{service}/panel/{action}', [ServiceController::class, 'panel'])->where('action', '[a-z0-9-]+')->middleware('throttle:20,1')->name('services.panel');
    Route::get('services/{service}/panel-status', [ServiceController::class, 'panelStatus'])->middleware('throttle:30,1')->name('services.panel-status');

    // Extras (resource options) in the middle of a billing period. A quote is maths only.
    Route::get('services/{service}/resources', [ResourceChangeController::class, 'show'])->name('services.resources');
    Route::post('services/{service}/resources/quote', [ResourceChangeController::class, 'quote'])->middleware('throttle:60,1')->name('services.resources.quote');
    Route::post('services/{service}/resources', [ResourceChangeController::class, 'store'])->middleware('throttle:10,1')->name('services.resources.store');
    Route::delete('services/{service}/resources', [ResourceChangeController::class, 'destroy'])->middleware('throttle:10,1')->name('services.resources.destroy');

    // Server panel tabs. Each client shares one limit over all services; the panel gate adds a
    // limit per service and section or action.
    Route::get('services/{service}/sections/{section}', [ServicePanelController::class, 'show'])
        ->where('section', '[a-z0-9-]{1,32}')
        ->middleware('throttle:panel-reads')
        ->name('services.sections.show');
    Route::post('services/{service}/sections/{section}/{action}', [ServicePanelController::class, 'action'])
        ->where(['section' => '[a-z0-9-]{1,32}', 'action' => '[a-z0-9-]{1,32}'])
        ->middleware('throttle:panel-actions')
        ->name('services.sections.action');

    // Browser console: open makes a single-use ticket, the page shows no secret, redeem hands the
    // connection details out once.
    Route::post('services/{service}/console', [ServiceConsoleController::class, 'open'])->middleware('throttle:10,1')->name('services.console.open');
    Route::get('services/{service}/console', [ServiceConsoleController::class, 'show'])->middleware('throttle:30,1')->name('services.console');
    Route::post('services/{service}/console/redeem', [ServiceConsoleController::class, 'redeem'])->middleware('throttle:20,1')->name('services.console.redeem');

    Route::get('domains', [DomainController::class, 'index'])->name('domains.index');
    Route::get('domains/{domain}', [DomainController::class, 'show'])->name('domains.show');
    Route::put('domains/{domain}/nameservers', [DomainController::class, 'nameservers'])->middleware('throttle:10,1')->name('domains.nameservers');
    Route::put('domains/{domain}/auto-renew', [DomainController::class, 'autoRenew'])->name('domains.auto-renew');
    Route::post('domains/{domain}/renew', [DomainController::class, 'renew'])->name('domains.renew');

    Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
    Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('invoices.pdf');
    Route::get('credit-notes/{creditNote}/pdf', [InvoiceController::class, 'creditNotePdf'])->name('credit-notes.pdf');
    Route::post('invoices/{invoice}/pay', [PaymentController::class, 'store'])->name('invoices.pay');
    Route::get('invoices/{invoice}/return/{gateway}', [PaymentController::class, 'return'])->name('invoices.return');
    Route::get('invoices/{invoice}/payment-status', [PaymentController::class, 'status'])->middleware('throttle:30,1')->name('invoices.payment-status');
    Route::post('invoices/{invoice}/pay-from-wallet', [WalletController::class, 'pay'])->middleware('throttle:10,1')->name('invoices.wallet');

    Route::get('quotes', [QuoteController::class, 'index'])->name('quotes.index');
    Route::get('quotes/{quote}', [QuoteController::class, 'show'])->name('quotes.show');
    Route::get('quotes/{quote}/pdf', [QuoteController::class, 'pdf'])->name('quotes.pdf');
    Route::post('quotes/{quote}/accept', [QuoteController::class, 'accept'])->middleware('throttle:10,1')->name('quotes.accept');
    Route::post('quotes/{quote}/decline', [QuoteController::class, 'decline'])->middleware('throttle:10,1')->name('quotes.decline');

    Route::get('affiliate', [AffiliateController::class, 'show'])->name('affiliate');
    Route::post('affiliate', [AffiliateController::class, 'join'])->middleware('throttle:5,1')->name('affiliate.join');
    Route::post('affiliate/withdraw', [AffiliateController::class, 'withdraw'])->middleware('throttle:5,1')->name('affiliate.withdraw');

    Route::get('wallet', [WalletController::class, 'show'])->name('wallet');
    Route::post('wallet', [WalletController::class, 'store'])->middleware('throttle:10,1')->name('wallet.store');

    Route::get('tickets', [TicketController::class, 'index'])->name('tickets.index');
    Route::get('tickets/new', [TicketController::class, 'create'])->name('tickets.create');
    Route::post('tickets', [TicketController::class, 'store'])->middleware(['throttle:10,1', 'captcha:tickets'])->name('tickets.store');
    Route::get('tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
    Route::get('tickets/{ticket}/files/{attachment}', [TicketController::class, 'attachment'])->name('tickets.attachment');
    Route::post('tickets/{ticket}/reply', [TicketController::class, 'reply'])->middleware('throttle:20,1')->name('tickets.reply');
    Route::post('tickets/{ticket}/close', [TicketController::class, 'close'])->name('tickets.close');

    Route::get('account', [AccountController::class, 'edit'])->name('account.edit');
    // Routes that check the current password (or an emailed code) share one limit per client, so a stolen session cannot guess it.
    Route::put('account', [AccountController::class, 'update'])->middleware('throttle:client-reauth')->name('account.update');
    Route::post('account/email-code', [AccountController::class, 'sendCode'])->middleware('throttle:3,1,client-code')->name('account.email-code');
    Route::put('account/password', [AccountController::class, 'password'])->middleware('throttle:client-reauth')->name('account.password');
    // Turning two-factor sign-in on asks for the password or an emailed code, like turning it off.
    Route::get('account/two-factor/{method}', [TwoFactorController::class, 'proof'])->whereIn('method', ['app', 'email'])->name('account.two-factor.proof');
    Route::post('account/two-factor/app', [TwoFactorController::class, 'startApp'])->middleware('throttle:client-reauth')->name('account.two-factor.app');
    Route::post('account/two-factor/app/confirm', [TwoFactorController::class, 'confirmApp'])->middleware('throttle:6,1')->name('account.two-factor.app.confirm');
    Route::post('account/two-factor/email', [TwoFactorController::class, 'startEmail'])->middleware(['throttle:client-reauth', 'throttle:3,1'])->name('account.two-factor.email');
    Route::post('account/two-factor/email/confirm', [TwoFactorController::class, 'confirmEmail'])->middleware('throttle:6,1')->name('account.two-factor.email.confirm');
    Route::delete('account/two-factor', [TwoFactorController::class, 'destroy'])->middleware('throttle:client-reauth')->name('account.two-factor.destroy');
    Route::get('account/data', [PrivacyController::class, 'export'])->middleware('throttle:3,10')->name('account.data');
    Route::post('account/erase-request', [PrivacyController::class, 'requestErasure'])->middleware('throttle:3,60')->name('account.erase-request');
    Route::post('account/passkeys/options', [PasskeyController::class, 'options'])->middleware('throttle:client-reauth')->name('account.passkeys.options');
    Route::post('account/passkeys', [PasskeyController::class, 'store'])->middleware('throttle:10,1')->name('account.passkeys.store');
    Route::delete('account/passkeys/{passkey}', [PasskeyController::class, 'destroy'])->name('account.passkeys.destroy');
    // Other people who get copies of the client's emails.
    Route::get('account/contacts', [ContactController::class, 'index'])->name('account.contacts.index');
    Route::post('account/contacts', [ContactController::class, 'store'])->middleware('throttle:10,1')->name('account.contacts.store');
    Route::put('account/contacts/{contact}', [ContactController::class, 'update'])->whereNumber('contact')->middleware('throttle:10,1')->name('account.contacts.update');
    Route::delete('account/contacts/{contact}', [ContactController::class, 'destroy'])->whereNumber('contact')->name('account.contacts.destroy');
    Route::delete('account/chat/{chatLink}', [AccountController::class, 'disconnectChat'])->name('account.chat.destroy');
    Route::get('account/payment-methods', [PaymentMethodController::class, 'index'])->name('account.payment-methods');
    Route::put('account/payment-methods/automatic', [PaymentMethodController::class, 'automatic'])->name('account.payment-methods.automatic');
    Route::put('account/payment-methods/{paymentMethod}/default', [PaymentMethodController::class, 'makeDefault'])->whereNumber('paymentMethod')->name('account.payment-methods.default');
    Route::delete('account/payment-methods/{paymentMethod}', [PaymentMethodController::class, 'destroy'])->whereNumber('paymentMethod')->name('account.payment-methods.destroy');
    Route::post('account/payment-methods/add/{gateway}', [PaymentMethodController::class, 'store'])->where('gateway', '[a-z0-9_-]+')->middleware('throttle:10,1')->name('account.payment-methods.store');
    Route::get('account/payment-methods/add/{gateway}/return', [PaymentMethodController::class, 'finish'])->where('gateway', '[a-z0-9_-]+')->name('account.payment-methods.return');
    Route::post('account/social/{provider}', [SocialLoginController::class, 'connect'])->whereIn('provider', array_keys(SocialLogin::PROVIDERS))->middleware('throttle:client-reauth')->name('account.social.connect');
    Route::delete('account/social/{provider}', [SocialLoginController::class, 'destroy'])->whereIn('provider', array_keys(SocialLogin::PROVIDERS))->name('account.social.destroy');
});
