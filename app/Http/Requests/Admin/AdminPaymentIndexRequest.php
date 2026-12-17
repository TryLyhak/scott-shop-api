<?php

namespace App\Http\Requests\Admin;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// GET /admin/payments: the filters of the payments list
class AdminPaymentIndexRequest extends FormRequest
{
    // The permission check already happens in the route middleware (payments.view)
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Order number, our payment reference, the bank's reference, or the customer's name or email
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Payment::STATUSES)],
            'method' => ['nullable', Rule::in(Order::PAYMENT_METHODS)],
            'gateway' => ['nullable', Rule::in(Payment::GATEWAYS)],
            // none = never refunded; awaiting_manual = approved but not sent in PayWay yet
            // open = flagged and waiting for a staff decision
            'flag' => ['nullable', Rule::in(['open', 'resolved', 'any'])],
            'refund' => ['nullable', Rule::in(['none', 'any', 'awaiting_manual', 'completed'])],
            // Days in Phnom Penh time (YYYY-MM-DD), on the day the payment was created
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'amount_desc', 'amount_asc'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
