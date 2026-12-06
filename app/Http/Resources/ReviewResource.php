<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'rating'     => (int) $this->rating,
            'title'      => $this->title,
            'comment'    => $this->comment,
            'status'     => $this->status,
            'reviewer'   => $this->reviewerName(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    // "Sok Dara" becomes "Sok D." so the full name and email stay private
    private function reviewerName(): string
    {
        $parts = preg_split('/\s+/', trim($this->user?->name ?? ''), -1, PREG_SPLIT_NO_EMPTY);

        if (! $parts) {
            return 'Customer';
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        return $parts[0] . ' ' . mb_strtoupper(mb_substr(end($parts), 0, 1)) . '.';
    }
}
