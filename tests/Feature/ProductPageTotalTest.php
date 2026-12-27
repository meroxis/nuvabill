<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Product;
use App\Models\TaxRule;
use App\Models\TldPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The store's product page: "Total due today" next to the choices, and the "Recommended" badge.
 */
class ProductPageTotalTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_page_shows_the_total_of_the_first_choice_with_setup_fee_and_tax(): void
    {
        $this->setSettings(['billing.currency' => 'USD', 'tax.enabled' => true]);
        TaxRule::create(['name' => 'VAT', 'rate' => 2000]);
        $product = Product::factory()->priced(1000)->withoutDomain()->create();
        $product->prices()->update(['setup_fee' => 500]);

        $this->get($this->url($product))
            ->assertOk()
            ->assertSee('Total due today')
            ->assertSee('x-text="total()">$18.00<', false)
            ->assertSee('VAT (20%)')
            ->assertSee($product->name.' renews at $12.00 monthly, with tax')
            ->assertSee('form="order-form"', false);
    }

    public function test_a_new_domain_says_what_it_costs_to_renew_before_the_client_orders(): void
    {
        $this->setSettings(['billing.currency' => 'USD', 'tax.enabled' => true, 'tax.domains' => true]);
        TaxRule::create(['name' => 'VAT', 'rate' => 500]);
        TldPrice::create(['tld' => 'com', 'currency' => 'USD', 'register_price' => 1199, 'transfer_price' => 1199, 'renew_price' => 1499, 'min_years' => 1, 'max_years' => 10, 'is_enabled' => true]);
        Http::fake();
        $product = Product::factory()->priced(899)->create(['requires_domain' => true, 'name' => 'Business']);
        $order = ['product_id' => $product->id, 'billing_cycle' => 'monthly', 'domain' => 'my-new-shop.com'];
        $texts = ['Business renews at $9.44 monthly, with tax', 'my-new-shop.com renews at $15.74 / year, with tax'];

        $this->postJson(route('store.api.quote'), $order + ['domain_action' => 'register'])
            ->assertOk()->assertJsonPath('renewal', '$9.44 monthly')->assertJsonPath('renewals', $texts);

        $this->post(route('cart.store'), $order + ['register_domain' => '1'])->assertSessionHasNoErrors();
        $this->get(route('cart.show'))->assertOk()->assertSee($texts);
        $this->get(route('checkout.show'))->assertOk()->assertSee($texts);

        // Prices that already include tax, and clients who pay none, see the plain price.
        $this->setSettings(['tax.inclusive' => true]);
        $this->get(route('cart.show'))->assertSee('Business renews at $8.99 monthly')->assertDontSee('with tax');
    }

    public function test_a_sold_out_plan_shows_no_total(): void
    {
        $product = Product::factory()->priced(1000)->withoutDomain()->create(['stock' => 0]);

        $this->get($this->url($product))->assertOk()->assertSee('This plan is sold out right now.')->assertDontSee('Total due today');
    }

    public function test_staff_mark_a_plan_as_recommended_and_the_store_shows_it(): void
    {
        $product = Product::factory()->priced(1000)->withoutDomain()->create();
        $this->get(route('store.group', $product->group))->assertOk()->assertDontSee('Recommended');

        $this->signInAdmin(Admin::factory()->create());
        $this->get(route('admin.products.edit', $product))->assertOk()->assertSee('Mark as recommended');
        $this->put(route('admin.products.update', $product), [
            'product_group_id' => $product->product_group_id, 'name' => $product->name, 'type' => $product->type->value,
            'auto_setup' => $product->auto_setup->value, 'is_visible' => '1', 'is_recommended' => '1',
            'prices' => ['monthly' => ['enabled' => '1', 'price' => '10.00', 'setup_fee' => '0']],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($product->fresh()->is_recommended);
        $this->get(route('admin.products.index'))->assertSee('Recommended');
        $this->get(route('store.group', $product->group))->assertSee('data-recommended', false)->assertSee('Recommended');
        $this->get($this->url($product->fresh()))->assertSee('Recommended');
    }

    private function url(Product $product): string
    {
        return route('store.product', [$product->group, $product]);
    }
}
