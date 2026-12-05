<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Role;
use Illuminate\Http\JsonResponse;

class RoleController extends Controller
{
    // GET /api/v1/admin/roles  (needs staff.manage).
    // The staff roles with what each one may do. The customer role is not a staff role.
    public function index(): JsonResponse
    {
        $roles = Role::query()
            ->where('name', '!=', 'customer')
            ->with('permissions')
            ->withCount('users')
            ->orderBy('id')
            ->get()
            ->map(fn($role) => [
                'name'         => $role->name,
                'display_name' => $role->display_name,
                'description'  => $role->description,
                'users_count'  => $role->users_count,
                'permissions'  => $role->permissions->pluck('name')->sort()->values(),
            ])
            ->values();

        return response()->json(['data' => $roles]);
    }
}
