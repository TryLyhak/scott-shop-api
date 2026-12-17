<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AdjustStockRequest extends FormRequest
{
    // The permission check already happens in the route middleware (inventory.adjust)
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Which option (required for a product with options, empty otherwise)
            'variant_id' => ['nullable', 'integer'],
            // + adds, - removes. 0 changes nothing, so it is refused.
            'change' => ['required', 'integer', 'not_in:0', 'min:-1000000', 'max:1000000'],
            // The quantity the staff member saw: if the stock changed since, nothing happens
            'expected_quantity' => ['required', 'integer', 'min:0'],
            // Why: e.g. "Delivery from the supplier" or "2 broken in the shop"
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
