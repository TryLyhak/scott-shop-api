<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// A refund, as the admin order page and the payments pages show it
class AdminRefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,   // completed or awaiting_manual
            'channel' => $this->channel, // simulated, cash or payway_manual
            'amount' => (float) $this->amount,
            'reason' => $this->reason,
            'restocked' => $this->restocked,
            'created_by' => $this->createdBy?->name,
            'created_at' => $this->created_at,
            'completed_by' => $this->completedBy?->name,
            'completed_at' => $this->completed_at,
            'portal_reference' => $this->portal_reference,
            'completion_note' => $this->completion_note,
        ];
    }
}
