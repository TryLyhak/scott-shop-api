<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The best-selling products, counted in units from the frozen order lines.
 * Cancelled and returned orders are not sales, so they never count.
 * Used by the admin dashboard (all products, all time) and the home page
 * (only products the shop may show and can sell now).
 */
class BestSellerService
{
    private const NOT_SOLD = ['cancelled', 'returned'];

    // The home page looks at the last 90 days...
    public const SHOP_WINDOW_DAYS = 90;

    // ...unless fewer than 4 products sold in that time: then it looks at all time
    public const SHOP_MIN_PRODUCTS = 4;

    /**
     * Products ranked by units sold (best first; the same units: lower product id first).
     * $since null = all time. $onlyThese = an optional query of product ids to keep.
     *
     * @return Collection<int, object{product_id: int, name: string, name_km: ?string, units: int, revenue: float}>
     */
    public function ranking(?CarbonInterface $since = null, ?int $limit = null, ?Builder $onlyThese = null): Collection
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            // The product's Khmer name today (the order line keeps the English name it was sold with)
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->whereNotIn('orders.status', self::NOT_SOLD)
            ->when($since, fn ($query) => $query->where('orders.created_at', '>=', $since))
            ->when($onlyThese, fn ($query) => $query->whereIn('order_items.product_id', $onlyThese))
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, MAX(order_items.product_name) as name, MAX(products.name_km) as name_km, SUM(order_items.quantity) as units, SUM(order_items.line_total) as revenue')
            ->orderByDesc('units')
            ->orderBy('order_items.product_id')
            ->when($limit, fn ($query) => $query->limit($limit))
            ->get()
            ->map(fn ($row) => (object) [
                'product_id' => (int) $row->product_id,
                'name' => $row->name,
                'name_km' => $row->name_km,
                'units' => (int) $row->units,
                'revenue' => round((float) $row->revenue, 2),
            ]);
    }

    /**
     * For the shop: up to $limit products that are active and in stock, best first,
     * loaded for the product card. Last 90 days, or all time when that gives fewer than 4.
     *
     * @return Collection<int, Product>
     */
    public function forShop(int $limit = 8): Collection
    {
        $ids = $this->ranking(now()->subDays(self::SHOP_WINDOW_DAYS), $limit, $this->sellableIds())->pluck('product_id');
        if ($ids->count() < self::SHOP_MIN_PRODUCTS) {
            $ids = $this->ranking(null, $limit, $this->sellableIds())->pluck('product_id');
        }

        $position = $ids->flip(); // product id => place in the ranking

        return Product::query()->forShop()->inStock()
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (Product $product) => $position[$product->id])
            ->values();
    }

    /**
     * Would forShop() find anything? One small query, for the shop menu (it is on every page).
     * No 90 days here: with fewer than 4 products forShop() looks at all time, so one old sale is enough.
     */
    public function hasAny(): bool
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNotIn('orders.status', self::NOT_SOLD)
            ->whereIn('order_items.product_id', $this->sellableIds())
            ->exists();
    }

    // The products the shop may show and can sell now
    private function sellableIds(): Builder
    {
        return Product::query()->visibleInShop()->inStock()->select('id');
    }
}
