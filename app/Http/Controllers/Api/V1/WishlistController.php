<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\Wishlist;
use App\Services\FlashSaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WishlistController extends Controller
{
    // The most products one customer may save
    private const MAX_ITEMS = 100;

    // GET /wishlist: the saved products, newest first
    public function index(Request $request)
    {
        $items = $this->wishlistOf($request)
            ->items()
            // Every relation the product card needs, loaded once for the whole list (no query per product)
            ->with(['product.category.parent', 'product.images', 'product.variants.values.attribute', 'product.'.FlashSaleService::RELATION])
            ->latest()
            ->get();

        // Hide products that were archived, or whose category was switched off, after being saved.
        // The saved rows stay: the product comes back when it is visible again.
        $products = $items
            ->pluck('product')
            ->filter(fn (?Product $product) => $product && $product->isVisibleInShop())
            ->values();

        return ProductResource::collection($products);
    }

    // GET /wishlist/ids: just the product numbers (for the heart icons)
    public function ids(Request $request): JsonResponse
    {
        // Only products the shop shows (the same list as the wishlist page, so the counts match)
        $ids = $this->wishlistOf($request)->items()
            ->whereHas('product', fn ($query) => $query->visibleInShop())
            ->pluck('product_id');

        return response()->json(['data' => $ids]);
    }

    // POST /wishlist/{product}: save a product (saving it twice is harmless)
    public function store(Request $request, Product $product): JsonResponse
    {
        // Only products that are on sale can be saved
        abort_unless($product->isVisibleInShop(), 404);

        $wishlist = $this->wishlistOf($request);

        if (
            ! $wishlist->items()->where('product_id', $product->id)->exists()
            && $wishlist->items()->count() >= self::MAX_ITEMS
        ) {
            return response()->json([
                'message' => __('shop.wishlist.full'),
            ], 422);
        }

        $item = $wishlist->items()->firstOrCreate(['product_id' => $product->id]);

        return response()->json(
            ['message' => __('shop.wishlist.added')],
            $item->wasRecentlyCreated ? 201 : 200,
        );
    }

    // DELETE /wishlist/{product}: remove a product (removing it twice is harmless)
    public function destroy(Request $request, Product $product): JsonResponse
    {
        $this->wishlistOf($request)
            ->items()
            ->where('product_id', $product->id)
            ->delete();

        return response()->json(['message' => __('shop.wishlist.removed')]);
    }

    // The wishlist of the signed-in user (created on first use)
    private function wishlistOf(Request $request): Wishlist
    {
        return Wishlist::firstOrCreate(['user_id' => $request->user()->id]);
    }
}
