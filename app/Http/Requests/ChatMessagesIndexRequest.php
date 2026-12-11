<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// Paging through a chat: before_id = older messages, after_id = newer ones (not both at once)
class ChatMessagesIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'before_id' => ['nullable', 'integer', 'min:1', 'prohibits:after_id'],
            'after_id' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
