<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// One in-app notification. There is no finished text here on purpose:
// the app turns "key" + "params" into a sentence in the reader's language.
class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,                                   // a uuid
            'key' => $this->data['key'] ?? $this->type,          // e.g. "order.status_changed"
            'params' => $this->data['params'] ?? [],             // e.g. {order_number, status}
            'read' => $this->read_at !== null,
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
