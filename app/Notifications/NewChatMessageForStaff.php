<?php

namespace App\Notifications;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Str;

// STAFF (chat.view, or only the assigned staff member): "New message from Dara: Hello, is the..."
// Sent only for the FIRST unread customer message, so ten quick messages give one notification.
class NewChatMessageForStaff extends ShopNotification
{
    public function __construct(
        public Conversation $conversation,
        public string $customerName,
        public Message $message,
    ) {}

    public function key(): string
    {
        return 'staff.chat.message';
    }

    public function params(): array
    {
        return [
            'conversation_id' => $this->conversation->id,
            'customer_name' => $this->customerName,
            // The customer's own words, so this part is not translated
            'preview' => Str::limit($this->message->body, 80),
        ];
    }
}
