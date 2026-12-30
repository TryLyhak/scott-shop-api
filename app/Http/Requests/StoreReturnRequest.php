<?php

namespace App\Http\Requests;

use App\Models\ReturnRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReturnRequest extends FormRequest
{
    // Any signed-in customer may send it; the service finds only their own orders
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::in(ReturnRequest::REASONS)],
            // Staff must know what is wrong. "I changed my mind" needs no explanation.
            'note' => ['nullable', 'required_unless:reason,changed_mind', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return ['note.required_unless' => __('shop.return.note_required')];
    }
}
