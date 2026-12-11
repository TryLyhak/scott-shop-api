<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// staff_id = the staff member to give the chat to, or null to unassign it.
// ChatService checks that this person is active staff who may answer chats.
class AssignConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'staff_id' => ['present', 'nullable', 'integer'],
        ];
    }
}
