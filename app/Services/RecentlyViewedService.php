<?php

namespace App\Services;

use App\Models\Product;
use App\Models\RecentlyViewedProduct;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recently viewed products of signed-in customers.
 * - one row per customer and product (a second view moves it to the top)
 * - at most 20 kept per customer; the shop shows the newest 8
 * - every query is limited to the customer's own user_id, so nobody sees another list
 */
class RecentlyViewedService
{
    // The column keeps milliseconds; a plain date text would drop them
    private const TIME_FORMAT = 'Y-m-d H:i:s.v';

    public const KEEP = 20;

    public const SHOW = 8;

    /**
     * Remember that the customer looked at this product now.
     * "Insert, or update viewed_at if the row exists" is ONE database statement, so two
     * views at the same moment cannot create a second row or fail on the unique key.
     */
    public function record(User $user, Product $product): void
    {
        RecentlyViewedProduct::query()->upsert(
            [['user_id' => $user->id, 'product_id' => $product->id, 'viewed_at' => now()->format(self::TIME_FORMAT)]],
            ['user_id', 'product_id'],
            ['viewed_at'],
        );

        $this->trim($user);
    }

    /**
     * After sign-in: add the list the guest kept in the browser.
     * Unknown or hidden products are skipped. A time in the future is treated as "now", and a
     * time more than a year ago as "one year ago" (a wrong clock can send a date the database
     * cannot store). A product already in the account keeps its newer time.
     *
     * @param  list<array{product_id: int, viewed_at?: string|null}>  $items
     */
    public function merge(User $user, array $items): void
    {
        $now = CarbonImmutable::now();
        $allowed = Product::query()->visibleInShop()
            ->whereIn('id', array_column($items, 'product_id'))
            ->pluck('id')
            ->flip();

        $rows = [];
        foreach ($items as $position => $item) {
            if (! $allowed->has($item['product_id'])) {
                continue;
            }
            // No time sent: keep the browser's order (the first one is the newest)
            $viewedAt = isset($item['viewed_at'])
                ? CarbonImmutable::parse($item['viewed_at'])->utc()
                : $now->subMilliseconds($position + 1);
            $rows[] = [
                'user_id' => $user->id,
                'product_id' => $item['product_id'],
                'viewed_at' => $viewedAt->min($now)->max($now->subYear())->format(self::TIME_FORMAT),
            ];
        }

        if ($rows !== []) {
            RecentlyViewedProduct::query()->upsert($rows, ['user_id', 'product_id'], [
                // Keep whichever view is newer: the account's or the browser's
                'viewed_at' => DB::raw('GREATEST(viewed_at, VALUES(viewed_at))'),
            ]);
        }

        $this->trim($user);
    }

    /**
     * The newest products the customer looked at that are still for sale (out-of-stock
     * ones included: their card shows the label).
     *
     * @return Collection<int, Product>
     */
    public function products(User $user, int $limit = self::SHOW): Collection
    {
        return RecentlyViewedProduct::query()
            ->where('user_id', $user->id)
            ->whereHas('product', fn ($query) => $query->visibleInShop())
            ->with(['product' => fn ($query) => $query->forShop()])
            ->orderByDesc('viewed_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->pluck('product');
    }

    public function clear(User $user): void
    {
        RecentlyViewedProduct::query()->where('user_id', $user->id)->delete();
    }

    // Delete everything after the newest 20 of this customer
    private function trim(User $user): void
    {
        $keep = RecentlyViewedProduct::query()
            ->where('user_id', $user->id)
            ->orderByDesc('viewed_at')
            ->orderByDesc('id')
            ->limit(self::KEEP)
            ->pluck('id');

        RecentlyViewedProduct::query()
            ->where('user_id', $user->id)
            ->whereNotIn('id', $keep)
            ->delete();
    }
}
