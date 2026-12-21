<?php

namespace App\Http\Requests;

use App\Models\ProductComparison;
use Illuminate\Foundation\Http\FormRequest;

// POST /compare/merge: {"ids": [3, 8]} the guest's browser list, right after sign-in
class MergeComparisonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // any signed-in user, for their own list only
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['present', 'array', 'max:'.ProductComparison::MAX_ITEMS],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_map('intval', $this->validated('ids'));
    }
}
