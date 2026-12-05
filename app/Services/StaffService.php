<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffService
{
    public function __construct(private AuditLogger $audit) {}

    // Creates a staff account with its roles
    public function create(User $actor, array $data): User
    {
        return DB::transaction(function () use ($actor, $data) {
            $user = User::create([
                'name'      => $data['name'],
                'email'     => $data['email'],
                'phone'     => $data['phone'] ?? null,
                'password'  => $data['password'],   // hashed by the model
                'is_active' => true,
            ]);

            $roles = collect($data['roles'])->unique()->sort()->values()->all();
            $user->roles()->sync(Role::whereIn('name', $roles)->pluck('id'));

            // The entry never contains the password
            $this->audit->record(
                $actor,
                'staff.created',
                "Created the staff account {$user->email} with the role(s): " . implode(', ', $roles),
                $user,
                ['roles' => $roles],
            );

            return $user->fresh('roles');
        });
    }

    // Edits the profile, the roles and the status of a staff account
    public function update(User $actor, int $staffId, array $data): User
    {
        return DB::transaction(function () use ($actor, $staffId, $data) {
            // Lock the row, so two changes at the same moment cannot collide.
            // Only staff accounts are found: a customer gives a 404.
            $user = User::staff()->with('roles')->lockForUpdate()->findOrFail($staffId);

            $isSelf = $user->id === $actor->id;
            $currentRoles = $user->roles->pluck('name')->sort()->values()->all();
            $newRoles = isset($data['roles'])
                ? collect($data['roles'])->unique()->sort()->values()->all()
                : $currentRoles;
            $rolesChanged = $newRoles !== $currentRoles;

            $newActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $user->is_active;
            $statusChanged = $newActive !== (bool) $user->is_active;

            // Nobody can change their own roles or status (that would be a way to lock oneself out)
            if ($isSelf && $rolesChanged) {
                throw ValidationException::withMessages(['roles' => ['You cannot change your own roles.']]);
            }
            if ($isSelf && $statusChanged) {
                throw ValidationException::withMessages(['is_active' => ['You cannot change the status of your own account.']]);
            }

            // There must always be at least one active Super Administrator
            $isSuper = in_array('super_admin', $currentRoles, true);
            $losesSuperRole = $isSuper && ! in_array('super_admin', $newRoles, true);
            $getsDeactivated = $statusChanged && ! $newActive;

            if ($user->is_active && $isSuper && ($losesSuperRole || $getsDeactivated)) {
                $this->ensureAnotherActiveSuperAdmin($user, $losesSuperRole ? 'roles' : 'is_active');
            }

            // The profile fields that really changed
            $changes = [];
            foreach (['name', 'email', 'phone'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== $user->{$field}) {
                    $changes[$field] = ['from' => $user->{$field}, 'to' => $data[$field]];
                }
            }

            if ($changes) {
                $user->update(array_map(fn($change) => $change['to'], $changes));

                $this->audit->record(
                    $actor,
                    'staff.updated',
                    "Updated the staff account {$user->email}: " . implode(', ', array_keys($changes)),
                    $user,
                    ['changes' => $changes],
                );
            }

            if ($rolesChanged) {
                $user->roles()->sync(Role::whereIn('name', $newRoles)->pluck('id'));

                $this->audit->record(
                    $actor,
                    'staff.roles_changed',
                    "Changed the roles of {$user->email} from " . implode(', ', $currentRoles) . ' to ' . implode(', ', $newRoles),
                    $user,
                    ['from' => $currentRoles, 'to' => $newRoles],
                );
            }

            if ($statusChanged) {
                $user->update(['is_active' => $newActive]);

                // A deactivated person is signed out everywhere at once
                if (! $newActive) {
                    $user->tokens()->delete();
                }

                $this->audit->record(
                    $actor,
                    $newActive ? 'staff.activated' : 'staff.deactivated',
                    ($newActive ? 'Activated' : 'Deactivated') . " the staff account {$user->email}",
                    $user,
                );
            }

            return $user->fresh('roles');
        });
    }

    // Sets a new password for a staff member and signs them out everywhere
    public function resetPassword(User $actor, int $staffId, string $password): void
    {
        DB::transaction(function () use ($actor, $staffId, $password) {
            $user = User::staff()->lockForUpdate()->findOrFail($staffId);

            if ($user->id === $actor->id) {
                throw ValidationException::withMessages([
                    'password' => ['You cannot reset your own password here.'],
                ]);
            }

            $user->update(['password' => $password]);   // hashed by the model
            $user->tokens()->delete();

            // The entry never contains the password
            $this->audit->record(
                $actor,
                'staff.password_reset',
                "Reset the password of {$user->email}. The account was signed out everywhere.",
                $user,
            );
        });
    }

    // Refuses the change when the user is the last active Super Administrator
    private function ensureAnotherActiveSuperAdmin(User $user, string $errorField): void
    {
        // Lock the other super admins too, so two of them cannot deactivate each other at the same moment
        $others = User::query()
            ->whereHas('roles', fn($roles) => $roles->where('name', 'super_admin'))
            ->where('is_active', true)
            ->where('id', '!=', $user->id)
            ->lockForUpdate()
            ->pluck('id');

        if ($others->isEmpty()) {
            throw ValidationException::withMessages([
                $errorField => ['There must always be at least one active Super Administrator.'],
            ]);
        }
    }
}
