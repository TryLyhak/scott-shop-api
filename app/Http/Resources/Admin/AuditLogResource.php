<?php

namespace App\Http\Resources\Admin;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuditLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'description' => self::withStaffNames($this->description),
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'metadata' => $this->metadata,
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at,
            // The person who did it (empty if that account no longer exists)
            'actor' => $this->whenLoaded('user', fn () => $this->user
                ? ['id' => $this->user->id, 'name' => $this->user->name, 'email' => $this->user->email]
                : null),
        ];
    }

    // Older entries say "staff #8". Entries can never be changed, so the name is put in
    // when they are shown ("staff #8" stays if that account no longer exists).
    private static function withStaffNames(string $description): string
    {
        return preg_replace_callback(
            '/staff #(\d+)/',
            fn (array $match) => User::whereKey((int) $match[1])->value('name') ?? $match[0],
            $description,
        );
    }
}
