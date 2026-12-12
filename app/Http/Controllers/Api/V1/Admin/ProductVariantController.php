<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveProductVariantRequest;
use App\Http\Resources\Admin\AdminProductVariantResource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ProductVariantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

// The variants of one product. The combination rules live in ProductVariantService.
class ProductVariantController extends Controller
{
    public function __construct(private ProductVariantService $variants) {}

    // GET /api/v1/admin/products/{product}/variants  (needs products.update)
    public function index(Product $product): AnonymousResourceCollection
    {
        $variants = $product->variants()->with(['product', 'values.attribute'])->get();

        return AdminProductVariantResource::collection($variants);
    }

    // POST /api/v1/admin/products/{product}/variants  (needs products.update)
    public function store(SaveProductVariantRequest $request, Product $product): JsonResponse
    {
        $variant = $this->variants->create($request->user(), $product, $request->validated());

        return response()->json([
            'message' => 'Variant created successfully',
            'data' => new AdminProductVariantResource($variant->fresh(['product', 'values.attribute'])),
        ], 201);
    }

    // PATCH /api/v1/admin/products/{product}/variants/{variant}  (needs products.update)
    public function update(SaveProductVariantRequest $request, Product $product, ProductVariant $variant): JsonResponse
    {
        $variant = $this->variants->update($request->user(), $product, $variant, $request->validated());

        return response()->json([
            'message' => 'Variant updated successfully',
            'data' => new AdminProductVariantResource($variant->fresh(['product', 'values.attribute'])),
        ]);
    }

    // DELETE /api/v1/admin/products/{product}/variants/{variant}  (needs products.update)
    public function destroy(Request $request, Product $product, ProductVariant $variant): JsonResponse
    {
        $wasLast = $this->variants->delete($request->user(), $product, $variant);

        return response()->json([
            'message' => $wasLast
                ? 'Variant deleted. It was the last one, so the product is now a simple product (has_variants = false).'
                : 'Variant deleted successfully',
            'has_variants' => ! $wasLast,
        ]);
    }
}
