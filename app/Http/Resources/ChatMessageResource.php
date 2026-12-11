<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// One chat message. The app shows the body as plain text, never as HTML.
class ChatMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'body' => $this->body,
            'sender_role' => $this->sender_role,                 // customer or staff
            'sender_name' => $this->whenLoaded('sender', fn () => $this->sender?->name),
            'read' => $this->read_at !== null,                   // the OTHER side has read it
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
