<?php

namespace App\Models;

use App\Enums\AutoSetup;
use App\Enums\BillingCycle;
use App\Enums\ProductType;
use App\Enums\ServiceStatus;
use App\Models\Concerns\Translatable;
use App\Provisioning\Hardware\MachineInventory;
use App\Seo\SeoTranslations;
use App\Seo\Sitemap;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    use Translatable;

    public const TRANSLATED_FIELDS = ['title' => 'name', 'body' => 'description'];

    /**
     * Services in these states hold none of their product's stock.
     */
    private const STATUSES_WITHOUT_STOCK = [ServiceStatus::Terminated, ServiceStatus::Cancelled];

    protected $fillable = [
        'product_group_id',
        'name',
        'slug',
        'type',
        'description',
        'is_visible',
        'is_recommended',
        'taxable',
        'requires_domain',
        'server_module',
        'server_id',
        'module_config',
        'auto_setup',
        'stock',
        'sort_order',
        'seo_title',
        'seo_description',
        'seo_hidden',
        'upgrade_product_ids',
        'panel_sections',
        'uses_machines',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'taxable' => true,
    ];

    protected function casts(): array
    {
        return [
            'type' => ProductType::class,
            'auto_setup' => AutoSetup::class,
            'is_visible' => 'boolean',
            'is_recommended' => 'boolean',
            'taxable' => 'boolean',
            'requires_domain' => 'boolean',
            'module_config' => 'array',
            'stock' => 'integer',
            'sort_order' => 'integer',
            'seo_hidden' => 'boolean',
            'upgrade_product_ids' => 'array',
            'panel_sections' => 'array',
            'uses_machines' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => Sitemap::forget());
        static::deleted(function (Product $product): void {
            SeoTranslations::forget($product);
            Sitemap::forget();
        });

        // A new web address or group: the old store address forwards to the new one.
        static::updated(function (Product $product): void {
            if ($product->wasChanged(['slug', 'product_group_id'])) {
                $oldGroup = ProductGroup::query()->find($product->getOriginal('product_group_id'));
                $product->unsetRelation('group');

                if ($oldGroup !== null && $product->group !== null) {
                    SeoRedirect::remember('store/'.$oldGroup->slug.'/'.$product->getOriginal('slug'), $product->storePath());
                }
            }
        });
    }

    /**
     * @return BelongsTo<ProductGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ProductGroup::class, 'product_group_id');
    }

    /**
     * @return HasMany<ProductPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return HasMany<Service, $this>
     */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /**
     * The resource sliders (extra RAM, IPs and so on) the product offers, in display order.
     *
     * @return HasMany<ResourceOption, $this>
     */
    public function resourceOptions(): HasMany
    {
        return $this->hasMany(ResourceOption::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The dedicated server machines this product can be sold as (when uses_machines is on).
     *
     * @return BelongsToMany<Machine, $this>
     */
    public function machines(): BelongsToMany
    {
        return $this->belongsToMany(Machine::class, 'machine_product');
    }

    /**
     * Whether staff left a client server panel feature (a section key such as "graphs") switched on
     * for this product. A section staff never saved a choice for uses the module's default.
     */
    public function panelSectionEnabled(string $key, bool $default): bool
    {
        $sections = $this->panel_sections;

        return is_array($sections) && array_key_exists($key, $sections) ? (bool) $sections[$key] : $default;
    }

    /**
     * @param  Builder<Product>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->where('is_visible', true);
    }

    /**
     * Products the store lists: shown in the store, in a group that is shown too.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeListedInStore(Builder $query): void
    {
        $query->where('is_visible', true)->whereHas('group', fn (Builder $group) => $group->where('is_visible', true));
    }

    /**
     * Whether visitors can order the product: it is shown in the store, and so is its group.
     * Hiding a group takes its products off sale, because its store pages are gone too. Items of
     * the marketplace store are the exception: they are kept in a hidden group on purpose and
     * sold from their own pages.
     */
    public function isOrderable(): bool
    {
        return $this->is_visible && ($this->group?->is_visible !== false || $this->isMarketplaceItem());
    }

    /**
     * A theme, extension or license sold on the marketplace store (see ItemPublisher::syncProduct()).
     */
    public function isMarketplaceItem(): bool
    {
        return (bool) config('nuvabill.marketplace.store') && filled($this->module_config['marketplace_item'] ?? null);
    }

    public function priceFor(string $currency, BillingCycle $cycle): ?ProductPrice
    {
        return $this->prices->first(
            fn (ProductPrice $price): bool => $price->currency === $currency && $price->billing_cycle === $cycle,
        );
    }

    /**
     * Prices in the given currency, ordered from the shortest cycle to the longest.
     *
     * @return Collection<int, ProductPrice>
     */
    public function pricesIn(string $currency): Collection
    {
        $order = array_flip(array_map(fn (BillingCycle $cycle): string => $cycle->value, BillingCycle::cases()));

        return $this->prices
            ->where('currency', $currency)
            ->sortBy(fn (ProductPrice $price): int => $order[$price->billing_cycle->value])
            ->values();
    }

    public function startingPrice(string $currency): ?ProductPrice
    {
        return $this->pricesIn($currency)->first();
    }

    public function isInStock(): bool
    {
        $left = $this->stockLeft();

        return $left === null || $left > 0;
    }

    /**
     * How many more can be sold, or null when the product has no stock limit. Each of its services
     * holds one, and so does each waiting plan change into it that will not count the stock when it
     * happens (see planChangesHoldingStock). Good for showing; where the answer decides a sale or a
     * plan change, use lockedStockLeft().
     *
     * A product sold from the hardware inventory (uses_machines) has as many left as it has free
     * linked machines; its stock column and plan changes do not count.
     */
    public function stockLeft(): ?int
    {
        if ($this->uses_machines) {
            return app(MachineInventory::class)->availableCount($this);
        }

        if ($this->stock === null) {
            return null;
        }

        return max(0, $this->stock - $this->servicesHoldingStock()->count() - $this->planChangesHoldingStock()->count());
    }

    /**
     * How many more can be sold, or null when the product has no stock limit, counted from the
     * newest saved rows. Each of its services holds one, and so does each waiting plan change into it
     * that will not count the stock when it happens (see planChangesHoldingStock). Use it where the
     * answer decides a sale or a plan change, inside that database transaction: the product's row and
     * then its services stay locked until it ends, so no other checkout can take one in the meantime.
     *
     * On MySQL and MariaDB a plain count can read an older snapshot of the transaction and miss an
     * order another checkout saved a moment ago. This locking read cannot. Call it before anything
     * else is read in the transaction. Lock rows in the one order checkouts, plan changes and resource
     * changes use, so two of them never wait for each other in a circle: a plan change or resource
     * change, then a client, then a coupon, then every product the transaction needs (in id order),
     * then machines (in id order), then resource options (in id order), then services (in id order),
     * then the services' resource rows. Never lock an earlier one after a later one: lock any other
     * product first, then call this.
     *
     * A product sold from the hardware inventory (uses_machines) locks its row, then its free linked
     * machines in id order, and has as many left as there are such machines.
     *
     * The waiting plan changes are counted with a plain read, after the locks, and are not locked:
     * applying a change locks the change before the products, so locking changes here could make
     * the two wait for each other. A client's plan change locks the product before it is saved, so
     * once this holds the product's lock, each such change is either saved, and seen by the plain
     * read, or waits for this transaction to end.
     */
    public function lockedStockLeft(): ?int
    {
        // A product deleted meanwhile has nothing left to sell.
        $saved = static::query()->whereKey($this->getKey())->lockForUpdate()->first(['id', 'stock', 'uses_machines']);

        if ($saved === null) {
            return 0;
        }

        if ($saved->uses_machines) {
            return app(MachineInventory::class)->lockedAvailableCount($saved);
        }

        if ($saved->stock === null) {
            return null;
        }

        // The ids are counted here because PostgreSQL cannot lock the rows of a COUNT. In id order,
        // so every caller locks them in the same order.
        $used = $this->servicesHoldingStock()->orderBy('services.id')->lockForUpdate()->pluck('services.id')->count();

        return max(0, $saved->stock - $used - $this->planChangesHoldingStock()->count());
    }

    /**
     * The services that hold one of the product's stock: all but terminated and cancelled ones.
     *
     * @return HasMany<Service, $this>
     */
    private function servicesHoldingStock(): HasMany
    {
        return $this->services()->whereNotIn('status', self::STATUSES_WITHOUT_STOCK);
    }

    /**
     * The waiting plan changes into the product that hold one of its stock: the ones that move their
     * service without counting the stock when they happen. Those are the changes that wait for the
     * renewal date and the ones staff made (staff may go past the limit). A client's change that is
     * paid first or happens now counts the stock when it happens, so it is not counted here and
     * never counts against itself. A change for a terminated or cancelled service holds nothing, as
     * that service would not hold stock on the new plan either. A stopped or applied change no
     * longer counts; an applied one is counted with the services.
     *
     * @return HasMany<PlanChange, $this>
     */
    private function planChangesHoldingStock(): HasMany
    {
        return $this->hasMany(PlanChange::class, 'to_product_id')
            ->where('status', PlanChange::STATUS_PENDING)
            ->where(fn (Builder $query): Builder => $query->where('mode', PlanChange::MODE_RENEWAL)->orWhereNotNull('admin_id'))
            ->whereHas('service', fn (Builder $query): Builder => $query->whereNotIn('status', self::STATUSES_WITHOUT_STOCK));
    }

    /**
     * The product's store address without the domain, for example store/web-hosting/starter.
     */
    public function storePath(): string
    {
        return 'store/'.$this->group?->slug.'/'.$this->slug;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
