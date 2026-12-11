<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AddCartItemRequest;
use App\Http\Requests\MergeCartRequest;
use App\Http\Requests\UpdateCartItemRequest;
use App\Models\Product;
use App\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    // GET /api/v1/cart  (needs a login)
    public function show(Request $request, CartService $carts): JsonResponse
    {
        // Always the signed-in customer's own cart, never one chosen by an ID in the address
        $cart = $request->user()->cart;

        return response()->json(['data' => $carts->summarize($cart)]);
    }

    // POST /api/v1/cart/items  (needs a login)
    public function store(AddCartItemRequest $request, CartService $carts): JsonResponse
    {
        $product = Product::findOrFail($request->validated('product_id'));
        $quantity = (int) ($request->validated('quantity') ?? 1);

        $variantId = $request->validated('variant_id');

        [, $created] = $carts->addItem(
            $request->user(),
            $product,
            $quantity,
            $variantId !== null ? (int) $variantId : null,
        );

        // Return the whole cart again, so the app can redraw it with the new totals
        return response()->json([
            'message' => $created ? __('shop.cart.added') : __('shop.cart.quantity_updated'),
            'data' => $carts->summarize($request->user()->cart()->first()),
        ], $created ? 201 : 200);
    }

    // POST /api/v1/cart/merge  (needs a login)
    public function merge(MergeCartRequest $request, CartService $carts): JsonResponse
    {
        $result = $carts->mergeItems($request->user(), $request->validated('items'));

        return response()->json([
            'message' => __('shop.cart.merged'),
            'merged' => $result['merged'],
            'adjusted' => $result['adjusted'],
            'skipped' => $result['skipped'],
            'data' => $carts->summarize($request->user()->cart()->first()),
        ]);
    }

    // PATCH /api/v1/cart/items/{item}  (needs a login)
    public function update(UpdateCartItemRequest $request, CartService $carts, int $item): JsonResponse
    {
        $carts->updateItem($request->user(), $item, (int) $request->validated('quantity'));

        return response()->json([
            'message' => __('shop.cart.quantity_updated'),
            'data' => $carts->summarize($request->user()->cart()->first()),
        ]);
    }

    // DELETE /api/v1/cart/items/{item}  (needs a login)
    public function destroy(Request $request, CartService $carts, int $item): JsonResponse
    {
        $carts->removeItem($request->user(), $item);

        return response()->json([
            'message' => __('shop.cart.removed'),
            'data' => $carts->summarize($request->user()->cart()->first()),
        ]);
    }

    // DELETE /api/v1/cart  (needs a login)
    public function clear(Request $request, CartService $carts): JsonResponse
    {
        $carts->clear($request->user());

        return response()->json([
            'message' => __('shop.cart.emptied'),
            'data' => $carts->summarize($request->user()->cart()->first()),
        ]);
    }
}
