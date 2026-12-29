<?php

namespace App\Models;

use App\Services\FlashSaleService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    // Columns we are allowed to fill with create() / update()
    protected $fillable = [
        'category_id',
        'name',
        'name_km',
        'slug',
        'description',
        'description_km',
        'brand',
        'price',
        'sale_price',
        'sku',
        'stock_quantity',
        'low_stock_threshold',
        'has_variants',
        'is_featured',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',  // always 2 decimals, e.g. "19.90"
            'sale_price' => 'decimal:2',
            'has_variants' => 'boolean',
            'is_featured' => 'boolean',
        ];
    }

    // The category this product belongs to
    // The name in the language of this request: name_km for Khmer when it is filled in, otherwise the English name
    public function displayName(): string
    {
        return app()->getLocale() === 'km' && filled($this->name_km) ? $this->name_km : $this->name;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    // The product's own switch: status "active" (it says nothing about its category).
    // The shop uses visibleInShop() or forShop(), which also check the category.
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    // The price the customer pays right now: the sale price if there is a valid one
    protected function currentPrice(): Attribute
    {
        return Attribute::get(function () {
            $onSale = $this->sale_price !== null && (float) $this->sale_price < (float) $this->price;

            return (float) ($onSale ? $this->sale_price : $this->price);
        });
    }

    // All images of this product, in gallery order
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    // The specifications, in the order staff put them
    public function specs(): HasMany
    {
        return $this->hasMany(ProductSpec::class)->orderBy('sort_order')->orderBy('id');
    }

    // This product's line in the flash sale that is running right now (null when there is none).
    // A product can only be in one live sale at a time, so there is at most one.
    // Eager-load it with ->with('liveFlashSaleItem.flashSale') to avoid one query per product.
    public function liveFlashSaleItem(): HasOne
    {
        return $this->hasOne(FlashSaleProduct::class)
            ->whereHas('flashSale', fn (Builder $sale) => $sale->live());
    }

    /**
     * SQL for the price the catalogue filters and sorts by: what a shopper pays without a flash sale.
     * Flash prices are left out on purpose: they change every few hours.
     *
     * - A product: its sale price, but only when it is lower than the normal price.
     * - A product with variants: the cheapest ACTIVE variant ("From $15"). A variant without
     *   its own price uses the product price. No active variant: the product's own price.
     */
    public static function catalogPriceSql(): string
    {
        $productPrice = 'CASE WHEN products.sale_price IS NOT NULL AND products.sale_price < products.price '
            .'THEN products.sale_price ELSE products.price END';

        // Same rule as ProductVariant: no own price = the product price (with its sale price)
        $variantPrice = "CASE WHEN v.price IS NULL THEN {$productPrice} "
            .'WHEN v.sale_price IS NOT NULL AND v.sale_price < v.price THEN v.sale_price ELSE v.price END';

        $cheapestVariant = "(SELECT MIN({$variantPrice}) FROM product_variants v "
            .'WHERE v.product_id = products.id AND v.is_active = 1)';

        return "(CASE WHEN products.has_variants = 1 THEN COALESCE({$cheapestVariant}, {$productPrice}) "
            ."ELSE {$productPrice} END)";
    }

    /**
     * SQL for the stock staff see: a product's own stock, or for a product with options
     * the total of its ACTIVE options (switched-off options cannot be sold).
     */
    public static function totalStockSql(): string
    {
        return '(CASE WHEN products.has_variants = 1 THEN COALESCE((SELECT SUM(v.stock_quantity) '
            .'FROM product_variants v WHERE v.product_id = products.id AND v.is_active = 1), 0) '
            .'ELSE products.stock_quantity END)';
    }

    // Adds "total_stock" and "is_low_stock" (same rules as above) to each product of the query
    public function scopeWithStockSummary(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('products.*');
        }

        $lowSql = '(CASE WHEN products.has_variants = 1 THEN EXISTS (SELECT 1 FROM product_variants v '
            .'WHERE v.product_id = products.id AND v.is_active = 1 AND v.stock_quantity <= products.low_stock_threshold) '
            .'ELSE products.stock_quantity <= products.low_stock_threshold END)';

        return $query->selectRaw(self::totalStockSql().' as total_stock')
            ->selectRaw($lowSql.' as is_low_stock');
    }

    /**
     * Low stock: a simple product at or under its warning level, or a product with
     * options where ANY active option is at or under the product's warning level.
     */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query->where(function (Builder $low) {
            $low->where(fn (Builder $simple) => $simple
                ->where('has_variants', false)
                ->whereColumn('stock_quantity', '<=', 'low_stock_threshold'))
                ->orWhere(fn (Builder $withOptions) => $withOptions
                    ->where('has_variants', true)
                    ->whereHas('variants', fn (Builder $variant) => $variant
                        ->where('is_active', true)
                        ->whereColumn('product_variants.stock_quantity', '<=', 'products.low_stock_threshold')));
        });
    }

    /**
     * In stock: a simple product with stock above 0, or a product with options where at
     * least one ACTIVE option has stock (the same rule as the "Out of stock" label).
     */
    public function scopeInStock(Builder $query): Builder
    {
        return $query->where(function (Builder $inStock) {
            $inStock->where(fn (Builder $simple) => $simple
                ->where('has_variants', false)
                ->where('stock_quantity', '>', 0))
                ->orWhere(fn (Builder $withOptions) => $withOptions
                    ->where('has_variants', true)
                    ->whereHas('variants', fn (Builder $variant) => $variant
                        ->where('is_active', true)
                        ->where('stock_quantity', '>', 0)));
        });
    }

    /**
     * THE SHOP RULE: a product shows in the shop only when it is active AND its category is
     * active AND (for a sub-category) the parent category is active too.
     * Nothing is deleted: when the category is switched on again, the product comes back.
     * Admin pages and past orders do not use this rule.
     */
    public function scopeVisibleInShop(Builder $query): Builder
    {
        return $query->active()->whereHas('category', fn (Builder $category) => $category->visible());
    }

    // The same rule for one product already loaded (load 'category.parent' first for a list)
    public function isVisibleInShop(): bool
    {
        return $this->status === 'active' && $this->category?->isVisible() === true;
    }

    /**
     * What the shop may show (see visibleInShop), with everything the product card needs
     * (category, pictures, options and a running flash sale) loaded in a few queries.
     */
    public function scopeForShop(Builder $query): Builder
    {
        return $query->visibleInShop()->with(['category', 'images', 'variants.values.attribute', FlashSaleService::RELATION]);
    }

    /**
     * The words of a shop search, ready for LIKE. At most 6 words. Each word is a list of
     * patterns, and one of them must fit: "batteries" is ["%batterie%", "%battery%"].
     *
     * @return list<list<string>>
     */
    public static function searchPatterns(string $search): array
    {
        $words = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn (string $word): array => array_map(
            fn (string $form): string => '%'.addcslashes($form, '%_\\').'%', // % and _ typed by the user are plain text, not wildcards
            self::singularForms($word),
        ), array_slice($words, 0, 6));
    }

    /**
     * An English plural becomes its singular, so "t-shirts" finds "T-Shirt". Any other word stays
     * as it is. The plural itself is still found, because LIKE also fits a part of a word.
     *
     * @return list<string>
     */
    private static function singularForms(string $word): array
    {
        // Only letters (a hyphen is fine: "t-shirts"), at least 3 before the "s", and not "dress"
        if (! preg_match('/^([a-z0-9]+-)*[a-z]{3,}s$/i', $word) || preg_match('/ss$/i', $word)) {
            return [$word];
        }

        return match (true) {
            // "hoodies" -> "hoodie", but "batteries" -> "battery": we cannot know, so try both
            preg_match('/[a-z]{3}ies$/i', $word) === 1 => [substr($word, 0, -1), substr($word, 0, -3).'y'],
            // "dresses", "watches", "brushes", "boxes" (not "cases": "cas" would also find "Casual")
            preg_match('/[a-z]{2}(ss|ch|sh|x)es$/i', $word) === 1 => [substr($word, 0, -2)],
            default => [substr($word, 0, -1)],
        };
    }

    // One of the patterns must fit one of the columns
    private static function whereFits(Builder $query, array $columns, array $patterns): Builder
    {
        return $query->where(function (Builder $fits) use ($columns, $patterns) {
            foreach ($patterns as $like) {
                $fits->orWhereAny($columns, 'like', $like);
            }
        });
    }

    // The shop search. EVERY word must fit, but each word may fit another part of the product:
    // its name, brand, description, category (or parent category), or an active option such as "Blue".
    public function scopeSearch(Builder $query, string $search): Builder
    {
        foreach (self::searchPatterns($search) as $patterns) {
            $query->where(function (Builder $fits) use ($patterns) {
                self::whereFits($fits, ['name', 'name_km', 'brand', 'description', 'description_km'], $patterns)
                    ->orWhereHas('category', fn (Builder $category) => $category
                        ->where(fn (Builder $names) => self::whereFits($names, ['name', 'name_km'], $patterns)
                            ->orWhereHas('parent', fn (Builder $parent) => self::whereFits($parent, ['name', 'name_km'], $patterns))))
                    ->orWhereHas('variants', fn (Builder $variant) => $variant
                        ->where('is_active', true)
                        ->whereHas('values', fn (Builder $value) => self::whereFits($value, ['value', 'value_km'], $patterns)));
            });
        }

        return $query;
    }

    // Best match first: the more words fit the name or the brand, the higher the product
    public function scopeOrderByBestMatch(Builder $query, string $search): Builder
    {
        $scores = [];
        $bindings = [];
        foreach (self::searchPatterns($search) as $patterns) {
            // 1 when the word fits (in any of its forms), otherwise 0
            $fits = array_fill(0, count($patterns), 'name LIKE ? OR COALESCE(name_km, \'\') LIKE ? OR COALESCE(brand, \'\') LIKE ?');
            $scores[] = '('.implode(' OR ', $fits).')';
            foreach ($patterns as $like) {
                array_push($bindings, $like, $like, $like);
            }
        }

        return $scores ? $query->orderByRaw(implode(' + ', $scores).' DESC', $bindings) : $query;
    }

    // The buyable versions of this product (only used when has_variants is true)
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('id');
    }
}
