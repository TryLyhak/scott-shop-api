<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;

class ReviewService
{
    // Has this customer received (delivered order) this product?
    public function hasPurchased(User $user, Product $product): bool
    {
        return Order::query()
            ->where('user_id', $user->id)
            ->where('status', 'delivered')
            ->whereHas('items', fn($items) => $items->where('product_id', $product->id))
            ->exists();
    }

    // Recalculate the average and the count stored on the product (approved reviews only)
    public function refreshProductStats(int $productId): void
    {
        $stats = Review::query()
            ->approved()
            ->where('product_id', $productId)
            ->selectRaw('COUNT(*) as total, COALESCE(AVG(rating), 0) as average')
            ->first();

        Product::query()->whereKey($productId)->update([
            'rating_average' => round((float) $stats->average, 2),
            'reviews_count'  => (int) $stats->total,
        ]);
    }

    // The numbers shown above the review list: average, count and a 5-to-1 star breakdown
    public function summary(int $productId): array
    {
        $counts = Review::query()
            ->approved()
            ->where('product_id', $productId)
            ->selectRaw('rating, COUNT(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $distribution = [];
        $count = 0;
        $sum = 0;

        foreach ([5, 4, 3, 2, 1] as $stars) {
            $number = (int) ($counts[$stars] ?? 0);
            $distribution[$stars] = $number;
            $count += $number;
            $sum += $stars * $number;
        }

        return [
            'average'      => $count > 0 ? round($sum / $count, 1) : 0,
            'count'        => $count,
            'distribution' => $distribution,
        ];
    }
}
