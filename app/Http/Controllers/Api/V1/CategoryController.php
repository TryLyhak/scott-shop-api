<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use App\Services\BestSellerService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CategoryController extends Controller
{
    // GET /api/v1/categories  (public, no login needed)
    public function index(BestSellerService $bestSellers): AnonymousResourceCollection
    {
        // Top-level active categories, each with its active children
        $categories = Category::query()
            ->where('is_active', true)
            ->whereNull('parent_id')
            ->with(['children' => fn($query) => $query->where('is_active', true)])
            ->orderBy('sort_order')
            ->get();

        // The shop menu hides its "Best sellers" link while the home page has no best sellers to show
        return CategoryResource::collection($categories)->additional([
            'meta' => ['has_best_sellers' => $bestSellers->hasAny()],
        ]);
    }
}
