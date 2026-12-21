<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CompareProductsRequest;
use App\Http\Requests\MergeComparisonRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ComparisonService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Compare up to 4 products side by side.
 * - products(): public, for anyone (guests send the ids from their browser list)
 * - the other actions: the signed-in user's own list (never an id of another user)
 */
class CompareController extends Controller
{
    public function __construct(private ComparisonService $comparisons) {}

    /**
     * GET /products/compare?ids=3,8  (public): the products with their prices, stock,
     * options and specs, in the order asked. Hidden or unknown ids come back in "missing".
     */
    public function products(CompareProductsRequest $request): JsonResponse
    {
        $ids = $request->ids();
        $found = Product::query()->forShop()->with('specs')->whereIn('id', $ids)->get()->keyBy('id');

        return response()->json([
            'data' => ProductResource::collection(
                collect($ids)->filter(fn (int $id) => $found->has($id))->map(fn (int $id) => $found[$id])->values()
            ),
            'missing' => array_values(array_diff($ids, $found->keys()->all())),
        ]);
    }

    // GET /compare: the ids in the signed-in user's list
    public function index(Request $request): JsonResponse
    {
        return $this->idsResponse($request);
    }

    // POST /compare/{product}: add (a 5th product is refused with a 422)
    public function store(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->status === 'active', 404);
        $this->comparisons->add($request->user(), $product);

        return $this->idsResponse($request);
    }

    // DELETE /compare/{product}: remove one (removing it twice is harmless)
    public function destroy(Request $request, int $product): JsonResponse
    {
        $this->comparisons->remove($request->user(), $product);

        return $this->idsResponse($request);
    }

    // DELETE /compare: remove all
    public function clear(Request $request): JsonResponse
    {
        $this->comparisons->clear($request->user());

        return $this->idsResponse($request);
    }

    // POST /compare/merge: right after sign-in, the browser list
    public function merge(MergeComparisonRequest $request): JsonResponse
    {
        $left = $this->comparisons->merge($request->user(), $request->ids());

        return $this->idsResponse($request, ['not_added' => $left]);
    }

    /** @param  array<string, mixed>  $extra */
    private function idsResponse(Request $request, array $extra = []): JsonResponse
    {
        return response()->json(['data' => $this->comparisons->ids($request->user())] + $extra);
    }
}
