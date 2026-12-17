<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// POST /admin/payments/{payment}/refund/complete: the PayWay refund was sent by hand
class CompleteRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route already checks payments.refund
    }

    public function rules(): array
    {
        return [
            // The refund number shown in the PayWay portal (optional, but helps later checks)
            'portal_reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
