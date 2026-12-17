<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// POST /admin/payments/{payment}/review and /confirm: why the staff member decided this
class PaymentFlagDecisionRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Kept in the audit trail and shown on the payment page
            'note' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
