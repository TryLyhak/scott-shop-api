<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductImageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'       => $this->id,
            // asset() builds the full address from the current request,
            // e.g. http://127.0.0.1:8000/storage/products/photo.jpg
            'url'      => asset('storage/' . $this->path),
            'alt_text' => $this->alt_text,
            'is_main'  => $this->is_main,
        ];
    }
}
