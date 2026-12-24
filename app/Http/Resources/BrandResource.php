<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BrandResource extends JsonResource
{
    // One brand row from BrandController: the name and how many shop products have it
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->brand,
            'count' => (int) $this->product_count,
        ];
    }
}
