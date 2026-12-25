<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AuditLogger
{
    /** The hidden metadata mark of a line written by a command (see asSystem()) */
    public const SYSTEM_MARK = 'by_system';

    private static bool $writingAsSystem = false;

    /**
     * Runs $work as "the system": lines written inside it without a staff member are marked,
     * so the audit page shows "System" (and not "Deleted account") for them.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function asSystem(callable $work): mixed
    {
        $before = self::$writingAsSystem;
        self::$writingAsSystem = true;

        try {
            return $work();
        } finally {
            self::$writingAsSystem = $before;
        }
    }

    // Writes one entry to the audit trail.
    // IMPORTANT: never put a password or any secret in the description or the metadata.
    public function record(
        ?User $actor,
        string $action,
        string $description,
        ?Model $subject = null,
        array $metadata = [],
    ): AuditLog {
        if ($actor === null && self::$writingAsSystem) {
            $metadata[self::SYSTEM_MARK] = true;
        }

        return AuditLog::create([
            'user_id' => $actor?->id,
            'action' => $action,
            'subject_type' => $subject ? Str::snake(class_basename($subject)) : null,
            'subject_id' => $subject?->getKey(),
            'description' => Str::limit($description, 480),
            'metadata' => $metadata ?: null,
            'ip_address' => request()->ip(),
        ]);
    }
}
