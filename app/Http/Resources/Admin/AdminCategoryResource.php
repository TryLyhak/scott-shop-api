<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminCategoryResource extends JsonResource
{
    // Staff see every category, including the ones that are switched off
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'parent_id'      => $this->parent_id,
            'name'           => $this->name,
            'name_km'        => $this->name_km,
            'slug'           => $this->slug,
            'description'    => $this->description,
            'image'          => $this->image ? asset('storage/' . $this->image) : null,
            'sort_order'     => $this->sort_order,
            'is_active'      => (bool) $this->is_active,
            // Only included when counted or loaded in the controller
            'products_count' => $this->whenCounted('products'),
            'children'       => AdminCategoryResource::collection($this->whenLoaded('children')),
        ];
    }
}
