<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class RecordCodPaymentRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // The cash collected. The service checks that it equals the order total.
            'amount' => ['required', 'numeric', 'min:0'],
            'note'   => ['nullable', 'string', 'max:500'],
        ];
    }
}
