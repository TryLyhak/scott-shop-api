<?php

namespace App\Http\Requests\Admin;

use App\Services\StockService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StockMovementIndexRequest extends FormRequest
{
    // The permission check already happens in the route middleware (inventory.view)
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Product name or SKU, or an option's SKU
            'search' => ['nullable', 'string', 'max:100'],
            'product_id' => ['nullable', 'integer'],
            'variant_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', Rule::in(StockService::REASONS)],
            'order' => ['nullable', 'string', 'max:30'],  // order number
            'user_id' => ['nullable', 'integer'],
            // Days in Phnom Penh time (YYYY-MM-DD)
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
