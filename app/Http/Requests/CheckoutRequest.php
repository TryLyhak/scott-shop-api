<?php

namespace App\Http\Requests;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CheckoutRequest extends FormRequest
{
    // Any signed-in customer may check out their own cart
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'address_id' => ['required', 'integer'],
            // cod, khqr, aba or acleda. Whether an online method works right now is checked in the service.
            'payment_method' => ['required', Rule::in(Order::PAYMENT_METHODS)],
            'customer_note' => ['nullable', 'string', 'max:500'],
            // Optional. The service checks it again and works out the discount itself.
            'coupon_code' => ['nullable', 'string', 'max:40'],
            // Optional. How many loyalty points to use. The service checks the balance and the limits.
            'redeem_points' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            // The total the customer saw. Never used as the price: the service works out the real total
            // and refuses the order when the two are different (then the customer must agree first).
            'expected_total' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            // A unique value made by the checkout page, so a repeated request creates no second order
            'idempotency_key' => ['required', 'string', 'min:16', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
        ];
    }

    // A checkout page opened before this rule existed does not send the total: ask for a refresh
    public function messages(): array
    {
        return ['expected_total.required' => __('shop.checkout.refresh_page')];
    }
}
