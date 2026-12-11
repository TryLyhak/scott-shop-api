<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NotificationIndexRequest extends FormRequest
{
    // Any logged-in user may read their OWN notifications (the route needs a login)
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'unread' => ['nullable', 'boolean'],                  // 1 = only the unread ones
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
