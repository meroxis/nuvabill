<?php

namespace Tests\Feature;

use App\Enums\ServiceStatus;
use App\Mail\TemplatedMessage;
use App\Models\Client;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Service;
use App\Support\Locales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * What a new customer reads while ordering and paying: in their language, and true at that moment.
 */
class CustomerMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const SIGN_UP = [
        'first_name' => 'کاروان', 'last_name' => 'ئەحمەد', 'email' => 'karwan@example.test', 'country' => 'IQ',
        'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
    ];

    public function test_the_language_of_the_sign_up_page_is_the_language_of_the_emails(): void
    {
        Mail::fake();

        $this->withSession([Locales::SESSION_CLIENT => 'ckb'])->post(route('client.register'), self::SIGN_UP)->assertSessionHasNoErrors();

        $this->assertSame('ckb', Client::query()->sole()->language);
        Mail::assertSent(TemplatedMessage::class, fn (TemplatedMessage $mail): bool => $mail->hasTo('karwan@example.test') && str_contains($mail->render(), 'dir="rtl"'));
    }

    public function test_a_sign_up_in_the_default_language_follows_the_default(): void
    {
        $this->post(route('client.register'), self::SIGN_UP)->assertSessionHasNoErrors();

        $this->assertNull(Client::query()->sole()->language);
    }

    public function test_a_language_picked_before_the_sign_in_is_kept_only_when_the_client_has_none(): void
    {
        $new = Client::factory()->create(['password' => 'secret-pass-1']);
        $german = Client::factory()->create(['password' => 'secret-pass-1', 'language' => 'de']);

        foreach ([$new, $german] as $client) {
            $this->withSession([Locales::SESSION_CLIENT => 'ar'])->post(route('client.login'), ['email' => $client->email, 'password' => 'secret-pass-1'])->assertRedirect();
            $this->assertAuthenticatedAs($client, 'web');
            $this->post(route('client.logout'));
        }

        $this->assertSame(['ar', 'de'], [$new->fresh()->language, $german->fresh()->language]);
    }

    public function test_a_paid_service_no_longer_asks_for_the_payment(): void
    {
        $client = Client::factory()->create();
        $service = Service::factory()->create(['client_id' => $client->id, 'status' => ServiceStatus::Pending]);
        $invoice = Invoice::factory()->create(['client_id' => $client->id, 'status' => 'unpaid']);
        $invoice->items()->create(['type' => 'service', 'service_id' => $service->id, 'description' => 'Starter', 'amount' => 399]);
        $page = fn () => $this->actingAs($client, 'web')->get(route('client.services.show', $service))->assertOk();

        $page()->assertSee('It starts as soon as the first invoice is paid.')->assertDontSee('We received your payment');

        $invoice->update(['status' => 'paid', 'paid_at' => now()]);

        $page()->assertSee('We received your payment and are setting up this service.')->assertDontSee('It starts as soon as the first invoice is paid.');
    }

    public function test_bank_details_keep_their_lines_and_say_what_happens_next(): void
    {
        $this->enableGateway('banktransfer', ['instructions' => "Bank: Test Bank\nIBAN: GB00 <b>1</b>\nReference: {invoice}"]);
        $invoice = Invoice::factory()->create(['number' => 'INV-0042', 'status' => 'unpaid']);

        $this->actingAs($invoice->client, 'web')->followingRedirects()
            ->post(route('client.invoices.pay', $invoice), ['gateway' => 'banktransfer'])
            ->assertOk()
            ->assertSee("Bank: Test Bank<br>\nIBAN: GB00 &lt;b&gt;1&lt;/b&gt;<br>\nReference: INV-0042", false)
            ->assertSee('We mark this invoice as paid and email you when it arrives.');
    }

    public function test_the_renewal_price_has_a_coupon_that_covers_every_payment(): void
    {
        $product = Product::factory()->priced(1000)->create(['requires_domain' => false]);
        $renewal = fn (string $code) => $this->postJson(route('store.api.quote'), ['product_id' => $product->id, 'billing_cycle' => 'monthly', 'coupon' => $code])->assertOk()->json('renewal');

        foreach (['EVERY' => [Coupon::RECURRING_EVERY, null, '$8.00'], 'FIRST' => [Coupon::RECURRING_FIRST, null, '$10.00'], 'THREE' => [Coupon::RECURRING_COUNT, 3, '$10.00']] as $code => [$recurring, $count, $price]) {
            Coupon::query()->create(['code' => $code, 'type' => 'percent', 'value' => 20, 'recurring' => $recurring, 'recurring_count' => $count, 'is_active' => true]);
            $this->assertStringContainsString($price, $renewal($code), $code);
        }
    }
}
