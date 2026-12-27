<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Product;
use App\Models\TaxRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertSee('form="order-form"', false);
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
