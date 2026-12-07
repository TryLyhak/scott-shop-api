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
            ->with(['product.category', 'product.images', 'product.'.FlashSaleService::RELATION])
            ->latest()
            ->get();

        // Hide products that were archived after being saved
        $products = $items
            ->pluck('product')
            ->filter(fn (?Product $product) => $product && $product->status === 'active')
            ->values();

        return ProductResource::collection($products);
    }

    // GET /wishlist/ids: just the product numbers (for the heart icons)
    public function ids(Request $request): JsonResponse
    {
        $ids = $this->wishlistOf($request)->items()->pluck('product_id');

        return response()->json(['data' => $ids]);
    }

    // POST /wishlist/{product}: save a product (saving it twice is harmless)
    public function store(Request $request, Product $product): JsonResponse
    {
        // Only products that are on sale can be saved
        abort_unless($product->status === 'active', 404);

        $wishlist = $this->wishlistOf($request);

        if (
            ! $wishlist->items()->where('product_id', $product->id)->exists()
            && $wishlist->items()->count() >= self::MAX_ITEMS
        ) {
            return response()->json([
                'message' => 'Your wishlist is full. Remove a product before adding another.',
            ], 422);
        }

        $item = $wishlist->items()->firstOrCreate(['product_id' => $product->id]);

        return response()->json(
            ['message' => 'Added to your wishlist.'],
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

        return response()->json(['message' => 'Removed from your wishlist.']);
    }

    // The wishlist of the signed-in user (created on first use)
    private function wishlistOf(Request $request): Wishlist
    {
        return Wishlist::firstOrCreate(['user_id' => $request->user()->id]);
    }
}
