<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// GET /products/lookup?ids=3,8,5 : a few products by id (e.g. the guest's recently viewed list)
class ProductLookupRequest extends FormRequest
{
    // The most products one lookup returns
    public const MAX_IDS = 20;

    public function authorize(): bool
    {
        return true; // public
    }

    // "3,8,5" becomes [3, 8, 5] before the rules run (an array ?ids[]= is accepted too)
    protected function prepareForValidation(): void
    {
        $ids = $this->input('ids');
        if (is_string($ids)) {
            $this->merge(['ids' => $ids === '' ? [] : explode(',', $ids)]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.static::MAX_IDS],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    /** @return array<int, int> the ids, in the order they were asked for */
    public function ids(): array
    {
        return array_map('intval', $this->validated('ids'));
    }
}
