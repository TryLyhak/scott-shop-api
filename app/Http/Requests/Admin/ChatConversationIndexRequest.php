<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ChatConversationIndexRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:open,closed'],
            'assigned' => ['nullable', 'in:me,unassigned,all'],
            'search' => ['nullable', 'string', 'max:100'],   // customer name or email
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
