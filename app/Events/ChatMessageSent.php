<?php

namespace App\Events;

use App\Http\Resources\ChatMessageResource;
use App\Models\Message;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

// A new chat message, pushed live to the chat itself and to the staff support list.
//
// ShouldBroadcastNow:        sent at once, no queue worker needed.
// ShouldDispatchAfterCommit: only after the message is really saved (never a rolled-back one).
// ShouldRescue:              if Reverb is not running, the error is logged and the message
//                            is still saved; the app's polling picks it up later.
class ChatMessageSent implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public int $conversationId;

    // The message as the API returns it (prepared now, so the payload never changes later)
    public array $message;

    public function __construct(Message $message)
    {
        $this->conversationId = $message->conversation_id;
        $this->message = (new ChatMessageResource($message->loadMissing('sender:id,name')))->resolve();
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("chat.conversation.{$this->conversationId}"),
            new PrivateChannel('chat.staff'),
        ];
    }

    // The app listens for ".chat.message"
    public function broadcastAs(): string
    {
        return 'chat.message';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'message' => $this->message,
        ];
    }
}
