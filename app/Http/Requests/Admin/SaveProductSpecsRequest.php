<?php

namespace App\Http\Requests\Admin;

use App\Models\ProductSpec;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /admin/products/{product}/specs: the whole list, in order (it replaces the old one).
 * {"specs": [{"name": "Screen", "name_km": "អេក្រង់", "value": "16 inch", "value_km": null}]}
 */
class SaveProductSpecsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // products.update is checked by the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'specs' => ['present', 'array', 'max:'.ProductSpec::MAX_PER_PRODUCT],
            'specs.*.name' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'specs.*.name_km' => ['nullable', 'string', 'max:100'],
            'specs.*.value' => ['required', 'string', 'max:255'],
            'specs.*.value_km' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'specs.max' => __('shop.specs.too_many', ['max' => ProductSpec::MAX_PER_PRODUCT]),
            'specs.*.name.distinct' => __('shop.specs.duplicate'),
        ];
    }

    /** @return list<array{name: string, name_km: ?string, value: string, value_km: ?string, sort_order: int}> */
    public function specs(): array
    {
        return array_values(array_map(fn (array $spec, int $position) => [
            'name' => $spec['name'],
            'name_km' => $spec['name_km'] ?? null,
            'value' => $spec['value'],
            'value_km' => $spec['value_km'] ?? null,
            'sort_order' => $position,
        ], $this->validated('specs'), array_keys($this->validated('specs'))));
    }
}
