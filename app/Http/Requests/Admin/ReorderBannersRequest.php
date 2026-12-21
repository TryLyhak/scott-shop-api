<?php

namespace App\Http\Requests\Admin;

use App\Models\PromotionalBanner;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

// PUT /admin/banners/order: {"ids": [3, 1, 2]}, every banner exactly once
class ReorderBannersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // promotions.manage is checked by the route
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'max:200'],
            'ids.*' => ['required', 'integer', 'distinct'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }
                $sent = collect($this->input('ids'))->map(fn ($id) => (int) $id)->sort()->values()->all();
                $saved = PromotionalBanner::query()->orderBy('id')->pluck('id')->all();
                if ($sent !== $saved) {
                    $validator->errors()->add('ids', 'Send every banner exactly once (the list may have changed: reload it).');
                }
            },
        ];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_map('intval', $this->input('ids'));
    }
}
