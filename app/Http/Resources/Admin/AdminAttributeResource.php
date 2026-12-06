<?php

namespace App\Http\Resources\Admin;

use App\Models\AttributeValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminAttributeResource extends JsonResource
{
    // One attribute of the library (Size, Color...) with its values
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'name_km' => $this->name_km,
            'slug' => $this->slug,
            'values' => $this->whenLoaded('values', fn () => $this->values->map(fn (AttributeValue $value) => [
                'id' => $value->id,
                'value' => $value->value,
                'value_km' => $value->value_km,
            ])),
        ];
    }
}
