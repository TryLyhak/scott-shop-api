<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveAttributeRequest;
use App\Http\Resources\Admin\AdminAttributeResource;
use App\Models\ProductAttribute;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// The library of variant attributes (Size, Color, Storage...) shared by all products
class AttributeController extends Controller
{
    // GET /api/v1/admin/attributes  (needs products.update)
    public function index(): AnonymousResourceCollection
    {
        $attributes = ProductAttribute::query()->with('values')->orderBy('name')->get();

        return AdminAttributeResource::collection($attributes);
    }

    // POST /api/v1/admin/attributes  (needs products.update)
    public function store(SaveAttributeRequest $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validated();

        // Build the slug from the name when none was typed
        $data['slug'] = $this->makeUniqueSlug($data['slug'] ?? $data['name']);

        $attribute = ProductAttribute::create($data);

        $audit->record($request->user(), 'attribute.created', "Created the attribute {$attribute->name}.", $attribute, [
            'name' => $attribute->name,
        ]);

        return response()->json([
            'message' => 'Attribute created successfully',
            'data' => new AdminAttributeResource($attribute->fresh()->load('values')),
        ], 201);
    }

    // PATCH /api/v1/admin/attributes/{attribute}  (needs products.update)
    public function update(SaveAttributeRequest $request, AuditLogger $audit, ProductAttribute $attribute): JsonResponse
    {
        $attribute->fill($request->validated());

        // Only what really changed, with the old and new values (short texts only)
        $changes = [];
        foreach (array_keys($attribute->getDirty()) as $field) {
            $changes[$field] = ['from' => $attribute->getOriginal($field), 'to' => $attribute->getAttribute($field)];
        }

        $attribute->save();

        if ($changes) {
            $audit->record($request->user(), 'attribute.updated', "Updated the attribute {$attribute->name}: ".implode(', ', array_keys($changes)).'.', $attribute, [
                'changes' => $changes,
            ]);
        }

        return response()->json([
            'message' => 'Attribute updated successfully',
            'data' => new AdminAttributeResource($attribute->load('values')),
        ]);
    }

    // DELETE /api/v1/admin/attributes/{attribute}  (needs products.update)
    // Its values are deleted too, so it is refused while any variant uses one of them.
    public function destroy(Request $request, AuditLogger $audit, ProductAttribute $attribute): JsonResponse
    {
        $variantCount = DB::table('product_variant_values')
            ->join('attribute_values', 'attribute_values.id', '=', 'product_variant_values.attribute_value_id')
            ->where('attribute_values.attribute_id', $attribute->id)
            ->distinct()
            ->count('product_variant_values.variant_id');

        if ($variantCount > 0) {
            return response()->json([
                'message' => "This attribute is used by {$variantCount} variant(s). Delete or change those variants first.",
            ], 409);
        }

        try {
            $attribute->delete();
        } catch (QueryException $e) {
            // The database refused too (for example, a variant was added a moment ago)
            if ($e->getCode() === '23000') {
                return response()->json([
                    'message' => 'This attribute is still used by a variant, so it cannot be deleted.',
                ], 409);
            }

            throw $e;
        }

        // Written only after the delete worked (a refused delete changed nothing)
        $audit->record($request->user(), 'attribute.deleted', "Deleted the attribute {$attribute->name}.", $attribute, [
            'name' => $attribute->name,
        ]);

        return response()->json(['message' => 'Attribute deleted successfully']);
    }

    // "Screen Size" becomes "screen-size". If it exists, we try screen-size-2, -3, ...
    private function makeUniqueSlug(string $source): string
    {
        $base = Str::slug($source) ?: 'attribute';
        $slug = $base;
        $counter = 2;

        while (ProductAttribute::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}
