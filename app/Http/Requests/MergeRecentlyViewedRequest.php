<?php

namespace App\Http\Requests;

use App\Services\RecentlyViewedService;
use Illuminate\Foundation\Http\FormRequest;

// POST /recently-viewed/merge: {"items": [{"product_id": 8, "viewed_at": "2026-12-21T09:00:00Z"}, ...]}
class MergeRecentlyViewedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // any signed-in user, for their own list only
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'items' => ['present', 'array', 'max:'.RecentlyViewedService::KEEP],
            'items.*.product_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.viewed_at' => ['nullable', 'date'],
        ];
    }

    /** @return list<array{product_id: int, viewed_at?: string|null}> */
    public function items(): array
    {
        return array_map(fn (array $item) => [
            'product_id' => (int) $item['product_id'],
            'viewed_at' => $item['viewed_at'] ?? null,
        ], $this->validated('items'));
    }
}
