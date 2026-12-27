<?php

namespace Tests\Feature\Billing;

use App\Billing\PaymentRecorder;
use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * What a client is told about a new order: money taken from the wallet, and when it starts.
 */
class NewOrderMessagesTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->product = Product::factory()->priced(1000)->create(['requires_domain' => false]);
    }

    private function fillCart(Client $client): void
    {
        $this->actingAs($client, 'web')->post(route('cart.store'), ['product_id' => $this->product->id, 'billing_cycle' => 'monthly'])->assertRedirect(route('cart.show'));
    }

    public function test_the_checkout_says_what_the_wallet_pays_and_the_order_message_repeats_it(): void
    {
        $client = Client::factory()->create(['credit' => 300]);
        $this->fillCart($client);

        $this->get(route('checkout.show'))->assertOk()->assertSeeInOrder(['Paid from your wallet', '-$3.00', 'Left to pay', '$7.00']);
        $client->forceFill(['credit' => 1000])->save();
        $this->get(route('checkout.show'))->assertSee('$0.00')->assertDontSee('Next you choose how to pay');
        $client->forceFill(['credit' => 300])->save();

        $this->post(route('checkout.store'))->assertSessionHas('status', fn (string $status): bool => str_ends_with($status, '$3.00 was paid from your wallet.'));
        $this->assertSame(700, Order::query()->sole()->invoice->balance());
    }

    public function test_nothing_is_said_when_the_wallet_does_not_pay(): void
    {
        $this->fillCart(Client::factory()->create(['credit' => 0]));
        $this->get(route('checkout.show'))->assertOk()->assertDontSee('Paid from your wallet');

        $this->setSettings(['wallet.auto_apply' => false]);
        $this->fillCart(Client::factory()->create(['credit' => 300]));
        $this->get(route('checkout.show'))->assertOk()->assertDontSee('Paid from your wallet');
        $this->post(route('checkout.store'))->assertSessionHas('status', fn (string $status): bool => ! str_contains($status, 'wallet'));
    }

    public function test_a_quick_order_says_what_the_wallet_pays(): void
    {
        $order = ['product_id' => $this->product->id, 'billing_cycle' => 'monthly'];
        $this->postJson(route('store.api.quote'), $order)->assertOk()->assertJsonPath('wallet', null);

        $this->actingAs(Client::factory()->create(['credit' => 5000]), 'web');
        $this->postJson(route('store.api.quote'), $order)->assertOk()->assertJsonPath('wallet', ['amount' => '$10.00', 'left' => '$0.00']);
        $this->post(route('order.store'), $order)->assertSessionHas('status', fn (string $status): bool => str_ends_with($status, '$10.00 was paid from your wallet.'));
    }

    public function test_an_unpaid_new_service_does_not_say_it_renews(): void
    {
        $client = Client::factory()->create();
        $this->fillCart($client);
        $this->post(route('checkout.store'));
        $order = Order::query()->sole();

        $this->get(route('client.services.index'))->assertOk()->assertSee('Starts when you pay the first invoice')->assertDontSee('Renews ');

        app(PaymentRecorder::class)->record($order->invoice, 1000, 'banktransfer', 'bank-1');
        $this->get(route('client.services.index'))->assertOk()->assertDontSee('Starts when you pay the first invoice');
    }
}
