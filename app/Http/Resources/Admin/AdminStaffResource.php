<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminStaffResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'email'      => $this->email,
            'phone'      => $this->phone,
            'is_active'  => (bool) $this->is_active,
            // True for the signed-in person's own row, so the screen can block risky buttons
            'is_you'     => $request->user()?->id === $this->id,
            'created_at' => $this->created_at,
            // Only included when the roles were loaded
            'roles'      => $this->whenLoaded('roles', fn() => $this->roles
                ->sortBy('id')
                ->map(fn($role) => ['name' => $role->name, 'display_name' => $role->display_name])
                ->values()),
        ];
    }
}
