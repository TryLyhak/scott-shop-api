<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

// Used for creating (POST) and editing (PATCH) a flash sale.
// POST needs every field. PATCH may send only the fields that change (e.g. just is_active).
// The "no overlapping sale" rule is checked in FlashSaleService, because it needs the database.
class SaveFlashSaleRequest extends FormRequest
{
    // The permission:promotions.manage middleware on the route does the checking
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        // "required" when creating, "sometimes" (only checked when present) when editing
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:120'],
            'name_km' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'starts_at' => [$required, 'date', new StorableDate],
            // A new sale must end in the future. An old sale can still be edited (e.g. renamed).
            'ends_at' => [
                $required,
                'date',
                new StorableDate,
                Rule::when($this->filled('starts_at'), ['after:starts_at']),
                Rule::when($creating, ['after:now']),
            ],
            'is_active' => ['sometimes', 'boolean'],

            'products' => [$required, 'array', 'min:1', 'max:200'],
            'products.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'products.*.discount_type' => ['required', Rule::in(['percent', 'fixed'])],
            'products.*.discount_value' => ['required', 'numeric', 'gt:0', 'max:99999999.99'],
        ];
    }

    // A percent discount cannot be above 100, and a fixed discount can never make the product
    // (or one of its options) free. Checked for each product line.
    public function after(): array
    {
        return [
            function ($validator) {
                foreach ((array) $this->input('products', []) as $index => $line) {
                    if (is_array($line) && ($line['discount_type'] ?? null) === 'percent' && (float) ($line['discount_value'] ?? 0) > 100) {
                        $validator->errors()->add("products.{$index}.discount_value", 'A percent discount cannot be more than 100.');
                    }
                }
            },
            fn ($validator) => $this->checkFixedDiscounts($validator),
        ];
    }

    /**
     * A fixed discount must be smaller than the cheapest full price a customer can buy:
     * the product price, or for a product with options the price of its cheapest active option.
     * (The flash discount is taken from that full price, see FlashSaleService::priceFor.)
     */
    private function checkFixedDiscounts(Validator $validator): void
    {
        // Only lines that passed the basic rules (a known product and a positive number)
        $lines = collect((array) $this->input('products', []))
            ->filter(fn ($line, $index) => is_array($line)
                && ($line['discount_type'] ?? null) === 'fixed'
                && is_numeric($line['discount_value'] ?? null)
                && ! $validator->errors()->has("products.{$index}.*"));

        if ($lines->isEmpty()) {
            return;
        }

        // One query for all the products, with their active options
        $products = Product::query()
            ->with(['variants' => fn ($query) => $query->where('is_active', true)])
            ->whereIn('id', $lines->pluck('product_id')->filter(fn ($id) => is_numeric($id)))
            ->get()
            ->keyBy('id');

        foreach ($lines as $index => $line) {
            $product = $products->get((int) ($line['product_id'] ?? 0));
            if (! $product) {
                continue;
            }

            // Prices in whole cents. An option without its own price uses the product price.
            $productCents = (int) round((float) $product->price * 100);
            $cheapestCents = $product->has_variants && $product->variants->isNotEmpty()
                ? $product->variants->min(fn ($variant) => $variant->price !== null ? (int) round((float) $variant->price * 100) : $productCents)
                : $productCents;

            if ((int) round((float) $line['discount_value'] * 100) >= $cheapestCents) {
                $validator->errors()->add(
                    "products.{$index}.discount_value",
                    __('shop.flash_sale.discount_too_big', ['price' => '$'.number_format($cheapestCents / 100, 2)]),
                );
            }
        }
    }

    public function messages(): array
    {
        return [
            'ends_at.after' => 'The end date must be after the start date, and in the future.',
            'products.min' => 'Add at least one product.',
            'products.*.product_id.distinct' => 'This product is in the list twice.',
            'products.*.product_id.exists' => 'This product does not exist.',
        ];
    }
}
