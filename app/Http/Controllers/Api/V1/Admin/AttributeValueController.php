<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveAttributeValueRequest;
use App\Models\AttributeValue;
use App\Models\ProductAttribute;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// The values of one attribute: S, M, L / Red, Blue...
class AttributeValueController extends Controller
{
    // POST /api/v1/admin/attributes/{attribute}/values  (needs products.update)
    public function store(SaveAttributeValueRequest $request, AuditLogger $audit, ProductAttribute $attribute): JsonResponse
    {
        $value = $attribute->values()->create($request->validated());

        $audit->record($request->user(), 'attribute_value.created', "Added the value {$value->value} to {$attribute->name}.", $value, [
            'attribute' => $attribute->name,
            'value' => $value->value,
        ]);

        return response()->json([
            'message' => 'Attribute value created successfully',
            'data' => $this->present($value->fresh()),
        ], 201);
    }

    // PATCH /api/v1/admin/attributes/{attribute}/values/{value}  (needs products.update)
    public function update(SaveAttributeValueRequest $request, AuditLogger $audit, ProductAttribute $attribute, AttributeValue $value): JsonResponse
    {
        $value->fill($request->validated());

        // Only what really changed, with the old and new values (short texts only)
        $changes = [];
        foreach (array_keys($value->getDirty()) as $field) {
            $changes[$field] = ['from' => $value->getOriginal($field), 'to' => $value->getAttribute($field)];
        }

        $value->save();

        if ($changes) {
            $audit->record($request->user(), 'attribute_value.updated', "Updated the value {$value->value} of {$attribute->name}: ".implode(', ', array_keys($changes)).'.', $value, [
                'changes' => $changes,
            ]);
        }

        return response()->json([
            'message' => 'Attribute value updated successfully',
            'data' => $this->present($value),
        ]);
    }

    // DELETE /api/v1/admin/attributes/{attribute}/values/{value}  (needs products.update)
    public function destroy(Request $request, AuditLogger $audit, ProductAttribute $attribute, AttributeValue $value): JsonResponse
    {
        $variantCount = $value->variants()->count();

        if ($variantCount > 0) {
            return response()->json([
                'message' => "This value is used by {$variantCount} variant(s). Delete or change those variants first.",
            ], 409);
        }

        try {
            $value->delete();
        } catch (QueryException $e) {
            // The database refused too (for example, a variant was added a moment ago)
            if ($e->getCode() === '23000') {
                return response()->json([
                    'message' => 'This value is still used by a variant, so it cannot be deleted.',
                ], 409);
            }

            throw $e;
        }

        // Written only after the delete worked (a refused delete changed nothing)
        $audit->record($request->user(), 'attribute_value.deleted', "Deleted the value {$value->value} of {$attribute->name}.", $value, [
            'attribute' => $attribute->name,
            'value' => $value->value,
        ]);

        return response()->json(['message' => 'Attribute value deleted successfully']);
    }

    /**
     * @return array{id: int, attribute_id: int, value: string, value_km: ?string}
     */
    private function present(AttributeValue $value): array
    {
        return [
            'id' => $value->id,
            'attribute_id' => $value->attribute_id,
            'value' => $value->value,
            'value_km' => $value->value_km,
        ];
    }
}
