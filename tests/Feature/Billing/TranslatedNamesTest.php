<?php

namespace Tests\Feature\Billing;

use App\Enums\ServiceStatus;
use App\Extensions\ExtensionManager;
use App\Models\Admin;
use App\Models\Client;
use App\Models\ContentTranslation;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceAddon;
use App\Seo\Seo;
use App\Support\ContentLanguages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Product, store group, add-on and payment method names in the client's language.
 */
class TranslatedNamesTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSettings(['locale.enabled' => ['en', 'de', 'ckb']]);
        $this->product = Product::factory()->priced(500)->create(['name' => 'Starter hosting', 'description' => 'Ten websites']);
        $this->product->saveTranslation('de', 'Einstiegspaket', 'Zehn Webseiten');
        $this->product->group->update(['name' => 'Hosting plans']);
        $this->product->group->saveTranslation('de', 'Hosting-Pakete', null);
    }

    public function test_the_store_shows_names_in_the_visitors_language_and_the_main_name_elsewhere(): void
    {
        $group = $this->product->group;

        foreach ([route('store.index'), route('store.group', $group), route('store.product', [$group, $this->product])] as $url) {
            $this->get($url.'?lang=de')->assertOk()->assertSee('Einstiegspaket')->assertSee('Hosting-Pakete')->assertDontSee('Starter hosting');
            // A real request starts with an empty head; here all requests share one app.
            $this->app->forgetInstance(Seo::class);
            $this->get($url.'?lang=ckb')->assertOk()->assertSee('Starter hosting')->assertDontSee('Einstiegspaket');
            $this->get($url.'?lang=en')->assertOk()->assertSee('Starter hosting')->assertDontSee('Einstiegspaket');
        }
    }

    public function test_an_order_shows_the_translation_and_the_invoice_keeps_the_main_name(): void
    {
        Mail::fake();
        $addon = ProductAddon::factory()->create(['name' => 'Daily backups', 'is_visible' => true]);
        $addon->prices()->create(['currency' => 'USD', 'billing_cycle' => 'monthly', 'price' => 200, 'setup_fee' => 0]);
        $addon->saveTranslation('de', 'Tägliche Sicherungen', null);
        $client = Client::factory()->create(['language' => 'de']);

        $this->actingAs($client, 'web')->post(route('cart.store').'?lang=de', ['product_id' => $this->product->id, 'billing_cycle' => 'monthly', 'domain' => 'shop.com', 'addons' => [$addon->id]])
            ->assertSessionHas('status', fn (string $status): bool => str_contains($status, 'Einstiegspaket'));
        $this->get(route('cart.show'))->assertSee('Einstiegspaket')->assertSee('Tägliche Sicherungen');
        $this->get(route('checkout.show'))->assertSee('Einstiegspaket');
        $this->post(route('checkout.store'));

        $lines = Order::query()->sole()->invoice->items->pluck('description')->implode("\n");
        $this->assertStringContainsString('Starter hosting', $lines);
        $this->assertStringContainsString('Daily backups', $lines);
        $this->assertStringNotContainsString('Einstiegspaket', $lines);
        $this->assertStringNotContainsString('Tägliche', $lines);
    }

    public function test_the_client_area_shows_the_translation_and_never_saves_it_over_the_main_name(): void
    {
        $client = Client::factory()->create(['language' => 'de']);
        $service = Service::factory()->for($client)->for($this->product)->create(['status' => ServiceStatus::Active]);
        $this->actingAs($client, 'web');

        foreach ([route('client.dashboard'), route('client.services.index'), route('client.services.show', $service)] as $url) {
            $this->get($url.'?lang=de')->assertOk()->assertSee('Einstiegspaket')->assertDontSee('Starter hosting');
        }

        app()->setLocale('de');
        $shown = $this->product->fresh();
        ContentLanguages::show([$shown]);
        $this->assertSame('Einstiegspaket', $shown->name);
        $shown->update(['sort_order' => 7]);
        $this->assertSame('Starter hosting', $this->product->fresh()->name);
    }

    public function test_the_service_page_shows_add_ons_in_the_clients_language(): void
    {
        $client = Client::factory()->create(['language' => 'de']);
        $service = Service::factory()->for($client)->for($this->product)->create(['status' => ServiceStatus::Active]);
        $addon = ProductAddon::factory()->create(['name' => 'Daily backups']);
        $addon->saveTranslation('de', 'Tägliche Sicherungen', null);
        $row = $service->addons()->create(['product_addon_id' => $addon->id, 'name' => 'Daily backups', 'recurring_amount' => 200, 'status' => ServiceAddon::STATUS_ACTIVE]);
        $service->addons()->create(['product_addon_id' => ProductAddon::factory()->create(['name' => 'Extra care'])->id, 'name' => 'Extra care', 'recurring_amount' => 100, 'status' => ServiceAddon::STATUS_ACTIVE]);
        $this->actingAs($client, 'web');

        $this->get(route('client.services.show', $service).'?lang=de')->assertOk()->assertSee('Tägliche Sicherungen')->assertSee('Extra care')->assertDontSee('Daily backups');
        $this->get(route('client.services.show', $service).'?lang=en')->assertOk()->assertSee('Daily backups')->assertDontSee('Tägliche Sicherungen');
        $this->assertSame('Daily backups', $row->fresh()->name);
    }

    public function test_staff_write_the_names_in_the_product_group_and_add_on_forms(): void
    {
        $this->signInAdmin(Admin::factory()->create());
        $texts = ['content_translations' => ['de' => ['title' => 'Neuer Name', 'body' => 'Neuer Text'], 'ckb' => ['title' => '', 'body' => '']]];
        $product = $this->product;
        $group = $product->group;
        $addon = ProductAddon::factory()->create();
        $prices = ['prices' => ['monthly' => ['enabled' => '1', 'price' => '10.00', 'setup_fee' => '0']]];

        $this->get(route('admin.products.edit', $product))->assertOk()->assertSee('Name and description in other languages')->assertSee('Einstiegspaket');
        $this->put(route('admin.products.update', $product), $prices + $texts + [
            'product_group_id' => $group->id, 'name' => $product->name, 'type' => $product->type->value,
            'auto_setup' => $product->auto_setup->value, 'is_visible' => '1',
        ])->assertSessionHasNoErrors();

        $this->get(route('admin.product-groups.edit', $group))->assertOk()->assertSee('content_translations[de][title]', false);
        $this->put(route('admin.product-groups.update', $group), $texts + ['name' => $group->name, 'slug' => $group->slug])->assertSessionHasNoErrors();
        $this->post(route('admin.product-groups.store'), $texts + ['name' => 'Servers', 'slug' => ''])->assertSessionHasNoErrors();

        $this->get(route('admin.product-addons.edit', $addon))->assertOk()->assertSee('content_translations[de][title]', false);
        $this->put(route('admin.product-addons.update', $addon), $prices + $texts + ['name' => $addon->name, 'is_visible' => '1'])->assertSessionHasNoErrors();
        $this->post(route('admin.product-addons.store'), $prices + $texts + ['name' => 'Backups', 'is_visible' => '1'])->assertSessionHasNoErrors();

        foreach ([$product, $group, ProductGroup::query()->where('name', 'Servers')->sole(), $addon, ProductAddon::query()->where('name', 'Backups')->sole()] as $model) {
            $row = $model->translations()->sole();
            $this->assertSame(['de', 'Neuer Name', 'Neuer Text'], [$row->locale, $row->title, $row->body], $model::class);
        }

        $this->put(route('admin.product-groups.update', $group), ['name' => $group->name, 'slug' => $group->slug, 'content_translations' => ['fr' => ['title' => 'Non']]])
            ->assertSessionHasErrors('content_translations');
        $this->assertSame(0, ContentTranslation::query()->where('locale', 'fr')->count());

        $this->delete(route('admin.product-addons.destroy', $addon))->assertSessionHasNoErrors();
        $this->assertSame(0, $addon->translations()->count(), 'Deleting it deletes its translations.');
    }

    public function test_payment_method_names_follow_the_language(): void
    {
        $this->enableGateway('banktransfer', ['instructions' => 'Pay to our bank.']);
        $name = function (string $locale): string {
            app()->setLocale($locale);

            return app(ExtensionManager::class)->gateway('banktransfer')->name();
        };

        $this->assertSame('Bank transfer', $name('en'));
        $this->assertSame('Banküberweisung', $name('de'));

        app()->setLocale('en');
        $this->signInAdmin(Admin::factory()->create());
        $this->get(route('admin.settings.gateways.edit', 'banktransfer'))->assertOk()->assertSee('display_name_de', false)->assertDontSee('display_name_en', false);
        $this->put(route('admin.settings.gateways.update', 'banktransfer'), ['enabled' => '1', 'settings' => [
            'display_name' => 'Pay at the bank', 'display_name_de' => 'Bei der Bank zahlen', 'instructions' => 'Pay to our bank.',
        ]])->assertSessionHasNoErrors();

        $this->assertSame('Pay at the bank', $name('en'));
        $this->assertSame('Bei der Bank zahlen', $name('de'));
        $this->assertSame('Pay at the bank', $name('ckb'));

        // The name in a language that is switched off for now is still there when it comes back.
        app()->setLocale('en');
        $this->setSettings(['locale.enabled' => ['en', 'ckb']]);
        $this->put(route('admin.settings.gateways.update', 'banktransfer'), ['enabled' => '1', 'settings' => [
            'display_name' => 'Pay by bank', 'instructions' => 'Pay to our bank.',
        ]])->assertSessionHasNoErrors();
        $this->setSettings(['locale.enabled' => ['en', 'de', 'ckb']]);

        $this->assertSame('Pay by bank', $name('en'));
        $this->assertSame('Bei der Bank zahlen', $name('de'));
    }
}
