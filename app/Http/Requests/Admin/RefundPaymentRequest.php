<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// POST /admin/payments/{payment}/refund. The amount is never sent: it is always the full payment.
class RefundPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route already checks payments.refund
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            // Put the items back in stock? Empty = the default for the order's status.
            // Ignored before shipping, where the stock always comes back.
            'restock' => ['nullable', 'boolean'],
        ];
    }
}
