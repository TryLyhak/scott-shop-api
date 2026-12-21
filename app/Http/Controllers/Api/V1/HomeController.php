<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\BannerResource;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\PromotionalBanner;
use App\Services\BestSellerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class HomeController extends Controller
{
    // How many products each home section shows
    private const SECTION_SIZE = 8;

    public function __construct(private BestSellerService $bestSellers) {}

    /**
     * GET /api/v1/home  (public): everything the home page shows, in one request.
     * Only active products that can be bought now (out-of-stock products are left out of
     * these sections). Prices come from ProductResource, the same as everywhere else.
     */
    public function index(): JsonResponse
    {
        $featured = Product::query()->forShop()->inStock()
            ->where('is_featured', true)
            ->latest()->orderByDesc('id')
            ->limit(self::SECTION_SIZE)
            ->get();

        $newArrivals = Product::query()->forShop()->inStock()
            ->latest()->orderByDesc('id')
            ->limit(self::SECTION_SIZE)
            ->get();

        // The banners showing now (switched on and inside their dates), in carousel order.
        // An empty list means the shop shows its 2 fixed slides instead.
        $banners = PromotionalBanner::query()->showingNow()->limit(PromotionalBanner::MAX_ACTIVE)->get();

        return response()->json([
            'data' => [
                'banners' => BannerResource::collection($banners),
                'featured' => ProductResource::collection($featured),
                'new_arrivals' => ProductResource::collection($newArrivals),
                'best_sellers' => ProductResource::collection($this->bestSellers->forShop(self::SECTION_SIZE)),
                'categories' => $this->categories(),
            ],
        ]);
    }

    /**
     * The active top-level categories with how many active products they hold
     * (their active sub-categories included). Empty categories are left out.
     */
    private function categories(): Collection
    {
        // Counted with the shop rule (a hidden category's products are not counted)
        $productsPerCategory = Product::query()->visibleInShop()
            ->selectRaw('category_id, COUNT(*) as products')
            ->groupBy('category_id')
            ->pluck('products', 'category_id');

        return Category::query()
            ->whereNull('parent_id')
            ->where('is_active', true)
            ->with(['children' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Category $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'name_km' => $category->name_km,
                'slug' => $category->slug,
                'product_count' => (int) ($productsPerCategory[$category->id] ?? 0)
                    + $category->children->sum(fn (Category $child) => (int) ($productsPerCategory[$child->id] ?? 0)),
            ])
            ->filter(fn (array $category) => $category['product_count'] > 0)
            ->values();
    }
}
