<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveProductSpecsRequest;
use App\Models\Product;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// The specifications of a product (needs products.update)
class ProductSpecController extends Controller
{
    // GET /admin/products/{product}/specs
    public function index(Product $product): JsonResponse
    {
        return response()->json(['data' => $this->rows($product)]);
    }

    // PUT /admin/products/{product}/specs: the new list replaces the old one
    public function update(SaveProductSpecsRequest $request, AuditLogger $audit, Product $product): JsonResponse
    {
        $before = $this->rows($product);
        $specs = $request->specs();

        // Delete and insert together: all or nothing
        DB::transaction(function () use ($product, $specs) {
            $product->specs()->delete();
            $product->specs()->createMany($specs);
        });

        $after = $this->rows($product);
        if ($after !== $before) {
            $audit->record($request->user(), 'product.specs_updated', "Updated the specifications of the product {$product->name}.", $product, [
                'before' => count($before),
                'after' => count($after),
                'names' => array_column($after, 'name'),
            ]);
        }

        return response()->json(['data' => $after]);
    }

    /** @return list<array{name: string, name_km: ?string, value: string, value_km: ?string}> */
    private function rows(Product $product): array
    {
        return $product->specs()->get(['name', 'name_km', 'value', 'value_km'])
            ->map(fn ($spec) => $spec->only(['name', 'name_km', 'value', 'value_km']))
            ->all();
    }
}
