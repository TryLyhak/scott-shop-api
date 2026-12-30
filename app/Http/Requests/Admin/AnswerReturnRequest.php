<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class AnswerReturnRequest extends FormRequest
{
    // The permission check already happens in the route middleware
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', 'in:approved,refused'],
            // Always needed, and shown to the customer: how to send it back, or why not
            'message' => ['required', 'string', 'max:500'],
        ];
    }
}
