<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveProductSpecsRequest;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;

// The specifications of a product (needs products.update)
class ProductSpecController extends Controller
{
    // GET /admin/products/{product}/specs
    public function index(Product $product, ProductService $products): JsonResponse
    {
        return response()->json(['data' => $products->specRows($product)]);
    }

    // PUT /admin/products/{product}/specs: the new list replaces the old one (see ProductService::saveSpecs())
    public function update(SaveProductSpecsRequest $request, ProductService $products, Product $product): JsonResponse
    {
        return response()->json(['data' => $products->saveSpecs($request->user(), $product, $request->specs())]);
    }
}
