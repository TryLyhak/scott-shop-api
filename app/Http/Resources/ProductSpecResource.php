<?php

namespace App\Http\Resources;

use App\Models\ProductSpec;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One specification row (the shop chooses the Khmer text when it exists).
 *
 * @mixin ProductSpec
 */
class ProductSpecResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->name,
            'name_km' => $this->name_km,
            'value' => $this->value,
            'value_km' => $this->value_km,
        ];
    }
}
