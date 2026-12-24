<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\BrandResource;
use App\Models\Product;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BrandController extends Controller
{
    /**
     * GET /api/v1/brands  (public, no login needed)
     *
     * Every brand of the products the shop shows, with how many products have it,
     * sorted by name. Out-of-stock products count too. One GROUP BY query.
     */
    public function index(): AnonymousResourceCollection
    {
        $brands = Product::query()
            ->visibleInShop() // the same rule as the product list: hidden products never count
            ->whereNotNull('brand')
            ->where('brand', '!=', '')
            ->select('brand')
            ->selectRaw('COUNT(*) as product_count')
            ->groupBy('brand')
            ->orderBy('brand')
            ->get();

        return BrandResource::collection($brands);
    }
}
