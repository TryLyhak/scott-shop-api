<?php

namespace App\Http\Requests;

use App\Services\CouponService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Used for creating (POST) and editing (PATCH) a coupon
class SaveCouponRequest extends FormRequest
{
    // The permission:promotions.manage middleware on the route does the checking
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('code')) {
            $this->merge(['code' => CouponService::normalize((string) $this->input('code'))]);
        }
    }

    public function rules(): array
    {
        $rules = [
            'description'        => ['nullable', 'string', 'max:255'],
            'type'               => ['required', Rule::in(['percent', 'fixed'])],
            // A percent discount cannot be above 100
            'value'              => ['required', 'numeric', 'gt:0', 'max:99999999.99', Rule::when($this->input('type') === 'percent', ['max:100'])],
            'min_subtotal'       => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'max_discount'       => ['nullable', 'numeric', 'gt:0', 'max:99999999.99'],
            'starts_at'          => ['nullable', 'date', new StorableDate],
            'expires_at'         => ['nullable', 'date', new StorableDate, Rule::when($this->filled('starts_at'), ['after:starts_at'])],
            'usage_limit'        => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'is_active'          => ['sometimes', 'boolean'],
        ];

        // The code can only be chosen when the coupon is created
        if ($this->isMethod('POST')) {
            $rules['code'] = ['required', 'string', 'min:3', 'max:40', 'regex:/^[A-Z0-9_-]+$/', 'unique:coupons,code'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'code.regex'   => 'The code may only contain letters, numbers, dashes and underscores.',
            'code.unique'  => 'This code already exists.',
            'value.max'    => 'A percent discount cannot be more than 100.',
            'expires_at.after' => 'The end date must be after the start date.',
        ];
    }
}
