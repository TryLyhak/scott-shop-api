<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
{
    // Decides which fields the API returns for one category
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'parent_id'   => $this->parent_id,
            'name'        => $this->name,
            'name_km'     => $this->name_km,
            'slug'        => $this->slug,
            'description' => $this->description,
            'image'       => $this->image,
            // Only included when the children were loaded in the controller
            'children'    => CategoryResource::collection($this->whenLoaded('children')),
        ];
    }
}
