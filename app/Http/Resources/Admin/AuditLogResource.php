<?php

namespace App\Http\Resources\Admin;

use App\Models\User;
use App\Services\AuditLogger;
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
            // The system mark is not a detail to show (it becomes by_system below)
            'metadata' => collect($this->metadata ?? [])->except(AuditLogger::SYSTEM_MARK)->all() ?: null,
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at,
            // The person who did it (empty if that account no longer exists)
            'actor' => $this->whenLoaded('user', fn () => $this->user
                ? ['id' => $this->user->id, 'name' => $this->user->name, 'email' => $this->user->email]
                : null),
            // Written by a command or by the shop itself, not by a person ("System" on the page).
            // A deleted account also has no user, but its lines are not marked.
            'by_system' => $this->user_id === null
                && (($this->metadata[AuditLogger::SYSTEM_MARK] ?? false) === true || str_starts_with($this->action, 'system.')),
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
