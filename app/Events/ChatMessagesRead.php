<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

// One side read the other side's messages: their ticks turn into "read" (✓✓).
// reader = "customer" or "staff". Every message from the OTHER side up to upToId is now read.
class ChatMessagesRead implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public function __construct(
        public int $conversationId,
        public string $reader,
        public int $upToId,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("chat.conversation.{$this->conversationId}")];
    }

    // The app listens for ".chat.read"
    public function broadcastAs(): string
    {
        return 'chat.read';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'reader' => $this->reader,
            'up_to_id' => $this->upToId,
        ];
    }
}
