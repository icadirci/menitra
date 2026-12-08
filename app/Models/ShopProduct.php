<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SetupDeviceRole;
use App\Enums\ShopProductKind;
use App\Enums\ShopStockStatus;
use App\Models\Concerns\HasTranslations;
use App\Models\Translations\ShopProductTranslation;
use App\Services\Media\PlatformMedia;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Physical product sold to businesses (platform data), managed in /admin:
 * a QR stand or a device (docs/architecture/setup-wizard.md § S2).
 * Never deleted: order lines reference it; deactivate instead.
 */
class ShopProduct extends Model
{
    use HasTranslations, HasUlids;

    /** @var list<string> */
    protected $fillable = [
        'price_amount',
        'image_path',
        'is_personalized',
        'stock_quantity',
        'max_per_order',
        'is_active',
        'sort_order',
        'kind',
        'setup_role',
        'stock_status',
        'supply_days',
        'shipping_amount',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'kind' => 'qr_stand',
        'stock_status' => 'in_stock',
    ];

    protected function casts(): array
    {
        return [
            'price_amount' => 'integer',
            'is_personalized' => 'boolean',
            'stock_quantity' => 'integer',
            'max_per_order' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'kind' => ShopProductKind::class,
            'setup_role' => SetupDeviceRole::class,
            'stock_status' => ShopStockStatus::class,
            'supply_days' => 'integer',
            'shipping_amount' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $product): void {
            // Devices are never printed with a code and only devices fill a wizard slot (also a CHECK).
            if ($product->isDevice()) {
                $product->is_personalized = false;
            } else {
                $product->setup_role = null;
            }

            if ($product->isDirty('image_path') && $product->image_path !== null && ! PlatformMedia::ownsIn($product->image_path, PlatformMedia::DIRECTORY)) {
                throw new InvalidArgumentException('image_path must point to the shop media directory.');
            }
        });

        static::updated(function (self $product): void {
            if ($product->wasChanged('image_path')) {
                app(PlatformMedia::class)->deleteAfterCommit($product->getOriginal('image_path'));
            }
        });
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function price(): Money
    {
        return Money::fromMinor($this->price_amount, $this->currency ?? 'TRY');
    }

    public const int MAX_GALLERY_IMAGES = 8;

    public function imageUrl(): ?string
    {
        return $this->image_path === null ? null : PlatformMedia::url($this->image_path);
    }

    /**
     * @return HasMany<ShopProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ShopProductImage::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Cover first, then the additional images.
     *
     * @return list<string>
     */
    public function imageUrls(): array
    {
        return array_values(array_filter([
            $this->imageUrl(),
            ...$this->images->map(fn (ShopProductImage $image): string => $image->url())->all(),
        ]));
    }

    /**
     * Replaces the additional images with $paths in this order. Removed rows
     * delete their file after commit; paths outside the shop directory are refused.
     *
     * @param  list<string>  $paths
     */
    public function syncGallery(array $paths): void
    {
        $paths = array_values(array_unique(array_filter($paths, 'is_string')));

        if (count($paths) > self::MAX_GALLERY_IMAGES) {
            throw new InvalidArgumentException('Too many gallery images.');
        }

        DB::transaction(function () use ($paths): void {
            $this->images()->get()
                ->reject(fn (ShopProductImage $image): bool => in_array($image->path, $paths, true))
                ->each(fn (ShopProductImage $image) => $image->delete());

            foreach ($paths as $position => $path) {
                $this->images()->updateOrCreate(['path' => $path], ['sort_order' => $position]);
            }
        });

        $this->unsetRelation('images');
    }

    /**
     * Full description with basic Markdown (bold, lists, links). Written by
     * super admins; raw HTML is stripped and unsafe links are dropped anyway.
     */
    public function descriptionHtml(): ?HtmlString
    {
        $description = trim((string) $this->translate()?->description);

        if ($description === '') {
            return null;
        }

        return new HtmlString(Str::markdown($description, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]));
    }

    /**
     * Plain-text summary for product cards (Markdown markers removed).
     */
    public function descriptionExcerpt(int $limit = 140): ?string
    {
        $html = $this->descriptionHtml()?->toHtml();

        if ($html === null) {
            return null;
        }

        // A space before each tag keeps words of adjacent blocks apart.
        $text = Str::squish(html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5));

        return $text === '' ? null : Str::limit($text, $limit);
    }

    public const int MAX_COMPONENTS = 10;

    /**
     * Components of a set (setup wizard S3); empty for single products.
     *
     * @return BelongsToMany<ShopProduct, $this>
     */
    public function components(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'shop_product_components', 'bundle_id', 'component_id')
            ->withPivot('quantity')
            ->withTimestamps()
            ->orderBy('shop_product_components.id');
    }

    public function isBundle(): bool
    {
        return $this->components->isNotEmpty();
    }

    /**
     * Wizard roles a set covers per piece: [role value => quantity].
     *
     * @return array<string, int>
     */
    public function coveredRoles(): array
    {
        $roles = [];

        foreach ($this->components as $component) {
            if ($component->setup_role !== null) {
                $roles[$component->setup_role->value] = ($roles[$component->setup_role->value] ?? 0) + (int) $component->pivot->quantity;
            }
        }

        return $roles;
    }

    /**
     * "1 × Till computer, 1 × Receipt printer", or null for single products.
     */
    public function contentsText(?string $locale = null): ?string
    {
        if (! $this->isBundle()) {
            return null;
        }

        return $this->components
            ->map(fn (self $component): string => $component->pivot->quantity.' × '.($component->translate($locale)?->name ?? $component->public_id))
            ->implode(', ');
    }

    /**
     * Replaces the set's components: [component id => quantity]. Only single
     * devices can be components (no nesting, never the set itself).
     *
     * @param  array<int|string, mixed>  $components
     */
    public function syncComponents(array $components): void
    {
        $pivot = [];

        foreach ($components as $id => $quantity) {
            $quantity = filter_var($quantity, FILTER_VALIDATE_INT);

            if ($quantity !== false && $quantity > 0) {
                $pivot[(int) $id] = ['quantity' => min(100, $quantity)];
            }
        }

        if (count($pivot) > self::MAX_COMPONENTS) {
            throw new InvalidArgumentException('Too many set components.');
        }

        if ($pivot !== [] && ! $this->isDevice()) {
            throw new InvalidArgumentException('Only devices can be sets.');
        }

        $valid = self::query()
            ->whereKey(array_keys($pivot))
            ->whereKeyNot($this->getKey())
            ->where('kind', ShopProductKind::Device)
            ->whereDoesntHave('components')
            ->count();

        if ($valid !== count($pivot)) {
            throw new InvalidArgumentException('Set components must be other single devices.');
        }

        $this->components()->sync($pivot);
        $this->unsetRelation('components');
    }

    /**
     * Extra shipping per unit on top of the order's flat shipping.
     */
    public function shippingPerUnit(): int
    {
        return (int) $this->shipping_amount;
    }

    public function isDevice(): bool
    {
        return $this->kind === ShopProductKind::Device;
    }

    /**
     * Whether paying for it takes stock: only counted products in stock.
     */
    public function tracksStock(): bool
    {
        return $this->stock_status === ShopStockStatus::InStock && $this->stock_quantity !== null;
    }

    /**
     * The most of this product one order may contain now (0 = sold out).
     * On-order products can always be supplied; their stock count is ignored.
     */
    public function availableQuantity(): int
    {
        return match ($this->stock_status) {
            ShopStockStatus::OutOfStock => 0,
            ShopStockStatus::OnOrder => $this->max_per_order,
            default => $this->stock_quantity === null
                ? $this->max_per_order
                : max(0, min($this->max_per_order, $this->stock_quantity)),
        };
    }

    /**
     * "Supplied on order · 5 business days", "Sold out", or null in stock.
     */
    public function availabilityText(): ?string
    {
        return match (true) {
            $this->availableQuantity() === 0 => __('shop.sold_out'),
            $this->stock_status === ShopStockStatus::OnOrder => $this->supply_days === null
                ? __('shop.on_order')
                : __('shop.on_order_days', ['days' => $this->supply_days]),
            default => null,
        };
    }

    protected function translationModel(): string
    {
        return ShopProductTranslation::class;
    }

    protected function translationFallbackLocale(): ?string
    {
        return config('locales.default');
    }
}
