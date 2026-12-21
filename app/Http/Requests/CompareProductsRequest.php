<?php

namespace App\Http\Requests;

use App\Models\ProductComparison;

// GET /products/compare?ids=3,8 : the same as a lookup, but at most 4 products (a 5th id is a 422)
class CompareProductsRequest extends ProductLookupRequest
{
    public const MAX_IDS = ProductComparison::MAX_ITEMS;

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['ids.max' => __('shop.compare.full', ['max' => self::MAX_IDS])];
    }
}
