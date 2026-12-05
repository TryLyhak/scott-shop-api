<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AuditLogger
{
    // Writes one entry to the audit trail.
    // IMPORTANT: never put a password or any secret in the description or the metadata.
    public function record(
        ?User $actor,
        string $action,
        string $description,
        ?Model $subject = null,
        array $metadata = [],
    ): AuditLog {
        return AuditLog::create([
            'user_id'      => $actor?->id,
            'action'       => $action,
            'subject_type' => $subject ? Str::snake(class_basename($subject)) : null,
            'subject_id'   => $subject?->getKey(),
            'description'  => Str::limit($description, 480),
            'metadata'     => $metadata ?: null,
            'ip_address'   => request()->ip(),
        ]);
    }
}
