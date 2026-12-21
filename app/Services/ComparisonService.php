<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductComparison;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The compare list of a signed-in customer: at most 4 products, each once.
 * Changes lock the customer's user row first, so two "add" clicks at the same moment
 * are handled one after the other and the list can never grow past 4.
 */
class ComparisonService
{
    /** @return list<int> the product ids, oldest first (hidden products left out) */
    public function ids(User $user): array
    {
        return ProductComparison::query()
            ->where('user_id', $user->id)
            ->whereHas('product', fn ($query) => $query->visibleInShop())
            ->orderBy('created_at')
            ->orderBy('id')
            // Rows of a switched-off category are kept; when they come back, the oldest 4 are shown
            ->limit(ProductComparison::MAX_ITEMS)
            ->pluck('product_id')
            ->all();
    }

    public function add(User $user, Product $product): void
    {
        DB::transaction(function () use ($user, $product) {
            $this->lockListOf($user);

            $list = ProductComparison::query()->where('user_id', $user->id);
            if ((clone $list)->where('product_id', $product->id)->exists()) {
                return; // already there: adding it twice is harmless
            }
            if ($this->countVisible($user) >= ProductComparison::MAX_ITEMS) {
                throw ValidationException::withMessages([
                    'product' => __('shop.compare.full', ['max' => ProductComparison::MAX_ITEMS]),
                ]);
            }
            // Rows of products that were hidden meanwhile no longer count: remove them
            $this->dropHidden($user);

            ProductComparison::create(['user_id' => $user->id, 'product_id' => $product->id]);
        });
    }

    public function remove(User $user, int $productId): void
    {
        ProductComparison::query()->where('user_id', $user->id)->where('product_id', $productId)->delete();
    }

    public function clear(User $user): void
    {
        ProductComparison::query()->where('user_id', $user->id)->delete();
    }

    /**
     * After sign-in: add the browser list after the products already in the account,
     * until the list holds 4. Hidden or unknown products are skipped.
     *
     * @param  list<int>  $ids
     * @return int how many browser products did not fit
     */
    public function merge(User $user, array $ids): int
    {
        return DB::transaction(function () use ($user, $ids) {
            $this->lockListOf($user);
            $this->dropHidden($user);

            $current = ProductComparison::query()->where('user_id', $user->id)->pluck('product_id')->all();
            $active = Product::query()->visibleInShop()->whereIn('id', $ids)->pluck('id')->flip();
            $new = array_values(array_filter($ids, fn (int $id) => $active->has($id) && ! in_array($id, $current, true)));

            $room = max(0, ProductComparison::MAX_ITEMS - count($current));
            foreach (array_slice($new, 0, $room) as $id) {
                ProductComparison::create(['user_id' => $user->id, 'product_id' => $id]);
            }

            return max(0, count($new) - $room);
        });
    }

    // Holds the customer's row until the transaction ends (a second request waits here)
    private function lockListOf(User $user): void
    {
        User::query()->whereKey($user->id)->lockForUpdate()->first();
    }

    private function countVisible(User $user): int
    {
        return ProductComparison::query()
            ->where('user_id', $user->id)
            ->whereHas('product', fn ($query) => $query->visibleInShop())
            ->count();
    }

    // Deletes the rows of ARCHIVED products only (their own status). Products hidden because
    // their category is switched off keep their row, so they come back with the category.
    private function dropHidden(User $user): void
    {
        ProductComparison::query()
            ->where('user_id', $user->id)
            ->whereDoesntHave('product', fn ($query) => $query->active())
            ->delete();
    }
}
