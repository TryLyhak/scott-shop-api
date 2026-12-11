<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductIndexRequest;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Services\FlashSaleService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProductController extends Controller
{
    // GET /api/v1/products  (public, no login needed)
    public function index(ProductIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        // Start with active products only, and load each category in one extra query
        $query = Product::query()->active()->with(['category', 'images', 'variants.values.attribute', FlashSaleService::RELATION]);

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

        if (! empty($filters['brand'])) {
            $query->where('brand', $filters['brand']);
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

    // GET /api/v1/products/{slug}  (public, no login needed)
    public function show(string $slug): ProductResource
    {
        // Only active products; firstOrFail() gives a 404 if none matches
        $product = Product::query()
            ->active()
            ->with('category', 'images', 'variants.values.attribute', FlashSaleService::RELATION)
            ->where('slug', $slug)
            ->firstOrFail();

        // Up to 4 other active products from the same category
        $related = Product::query()
            ->active()
            ->with('category', 'images', 'variants.values.attribute', FlashSaleService::RELATION)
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
