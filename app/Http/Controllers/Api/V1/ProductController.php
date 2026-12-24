<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductIndexRequest;
use App\Http\Requests\ProductLookupRequest;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProductController extends Controller
{
    // GET /api/v1/products  (public, no login needed)
    public function index(ProductIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        // Start with active products only, and load each category in one extra query
        $query = Product::query()->forShop();

        // Search in the English name, Khmer name and brand
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('name_km', 'like', $like)
                    ->orWhere('brand', 'like', $like);
            });
        }

        // Category filter by slug. A parent category also includes its children.
        if (! empty($filters['category'])) {
            $category = Category::where('slug', $filters['category'])->first();
            $categoryIds = $category
                ? $category->children()->pluck('id')->push($category->id)
                : collect(); // unknown slug = no results
            $query->whereIn('category_id', $categoryIds);
        }

        // One or more brands (exact names; MySQL ignores letter case)
        if (! empty($filters['brand'])) {
            $query->whereIn('brand', $filters['brand']);
        }

        // Only what can be bought now (same rule as the "Out of stock" label). It is part of
        // the same SQL query, so the total and the pages count only these products.
        if ($request->boolean('in_stock')) {
            $query->inStock();
        }

        // Price filters and sorting use the price the customer pays (a lower sale price,
        // or the cheapest active variant). See Product::catalogPriceSql().
        $catalogPrice = Product::catalogPriceSql();

        if (isset($filters['min_price'])) {
            $query->whereRaw("{$catalogPrice} >= ?", [$filters['min_price']]);
        }
        if (isset($filters['max_price'])) {
            $query->whereRaw("{$catalogPrice} <= ?", [$filters['max_price']]);
        }

        // Sorting (newest is the default). The id keeps products with the same price in a fixed order.
        match ($filters['sort'] ?? 'newest') {
            'price_asc' => $query->orderByRaw("{$catalogPrice} asc")->orderBy('id'),
            'price_desc' => $query->orderByRaw("{$catalogPrice} desc")->orderBy('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        // Pagination: 12 per page by default, never more than 50
        $products = $query->paginate($filters['per_page'] ?? 12)->withQueryString();

        return ProductResource::collection($products);
    }

    /**
     * GET /api/v1/products/lookup?ids=3,8,5  (public): up to 20 products by id, in the
     * order asked for. Only active products; out-of-stock ones are included (the card
     * shows the label). "missing" lists the ids that are hidden or unknown, so the app
     * can remove them from a list it keeps (e.g. a guest's recently viewed products).
     */
    public function lookup(ProductLookupRequest $request): JsonResponse
    {
        $ids = $request->ids();
        $found = Product::query()->forShop()->whereIn('id', $ids)->get()->keyBy('id');

        $inOrder = collect($ids)->filter(fn (int $id) => $found->has($id))->map(fn (int $id) => $found[$id])->values();

        return response()->json([
            'data' => ProductResource::collection($inOrder),
            'missing' => array_values(array_diff($ids, $found->keys()->all())),
        ]);
    }

    // GET /api/v1/products/{slug}  (public, no login needed)
    public function show(string $slug): ProductResource
    {
        // Only active products; firstOrFail() gives a 404 if none matches
        $product = Product::query()
            ->forShop()
            ->where('slug', $slug)
            ->firstOrFail();

        // Up to 4 other active products from the same category
        $related = Product::query()
            ->forShop()
            ->where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->latest()
            ->limit(4)
            ->get();

        // "related" is returned next to "data" in the JSON response
        return (new ProductResource($product))->additional([
            'related' => ProductResource::collection($related),
        ]);
    }
}
