<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\MergeRecentlyViewedRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\RecentlyViewedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The signed-in user's recently viewed products. Every action uses $request->user(),
 * never an id from the request, so a customer only ever reads or changes their own list.
 */
class RecentlyViewedController extends Controller
{
    public function __construct(private RecentlyViewedService $recentlyViewed) {}

    // GET /recently-viewed: the newest 8, newest first
    public function index(Request $request): AnonymousResourceCollection
    {
        return ProductResource::collection($this->recentlyViewed->products($request->user()));
    }

    // POST /recently-viewed/{product}: the product page was opened
    public function store(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->status === 'active', 404);

        $this->recentlyViewed->record($request->user(), $product);

        return response()->json(null, 204);
    }

    // POST /recently-viewed/merge: right after sign-in, the list the guest kept in the browser
    public function merge(MergeRecentlyViewedRequest $request): AnonymousResourceCollection
    {
        $this->recentlyViewed->merge($request->user(), $request->items());

        return $this->index($request);
    }

    // DELETE /recently-viewed: the Clear button
    public function destroy(Request $request): JsonResponse
    {
        $this->recentlyViewed->clear($request->user());

        return response()->json(null, 204);
    }
}
