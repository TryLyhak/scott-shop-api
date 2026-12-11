<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// One chat message, from a customer or from staff.
// Laravel already trims the text, and turns "   " into null, so "required" also refuses only spaces.
class ChatMessageRequest extends FormRequest
{
    // Who may send is checked by the route (login, permission) and the controller
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:2000'],
        ];
    }
}
