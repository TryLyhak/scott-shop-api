<?php

namespace App\Events;

use App\Http\Resources\Admin\AdminConversationResource;
use App\Models\Conversation;
use App\Services\ChatService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

// A chat changed: new message, read, assigned, closed or reopened.
// Keeps the staff support list up to date, and tells the customer when their chat closes or reopens.
class ConversationUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public int $conversationId;

    // The same row the support list shows (prepared now, inside the transaction)
    public array $conversation;

    public function __construct(Conversation $conversation)
    {
        $this->conversationId = $conversation->id;

        // A fresh copy: the caller's model is never changed (it may still be saved later)
        $copy = $conversation->fresh(['customer:id,name,email', 'assignee:id,name', 'latestMessage']);
        $copy->unread_count = app(ChatService::class)->unreadForStaff($copy);

        $this->conversation = (new AdminConversationResource($copy))->resolve();
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('chat.staff'),
            new PrivateChannel("chat.conversation.{$this->conversationId}"),
        ];
    }

    // The app listens for ".chat.conversation"
    public function broadcastAs(): string
    {
        return 'chat.conversation';
    }

    public function broadcastWith(): array
    {
        return ['conversation' => $this->conversation];
    }
}
