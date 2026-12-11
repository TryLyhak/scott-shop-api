<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminStaffIndexRequest;
use App\Http\Requests\Admin\ResetStaffPasswordRequest;
use App\Http\Requests\Admin\StoreStaffRequest;
use App\Http\Requests\Admin\UpdateStaffRequest;
use App\Http\Resources\Admin\AdminStaffResource;
use App\Models\User;
use App\Services\StaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StaffController extends Controller
{
    // GET /api/v1/admin/staff  (needs staff.manage)
    public function index(AdminStaffIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $query = User::staff()->with('roles');

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like);
            });
        }

        // "false" and "0" are real filters, so this must not use empty()
        if (isset($filters['is_active'])) {
            $query->where('is_active', $filters['is_active']);
        }

        if (! empty($filters['role'])) {
            $query->whereHas('roles', fn ($roles) => $roles->where('name', $filters['role']));
        }

        match ($filters['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('id'),
            'name' => $query->orderBy('name')->orderBy('id'),
            default => $query->orderByDesc('id'),
        };

        return AdminStaffResource::collection($query->paginate($filters['per_page'] ?? 15)->withQueryString());
    }

    // GET /api/v1/admin/staff/{staff}  (needs staff.manage)
    public function show(int $staff): JsonResponse
    {
        // Only staff accounts: a customer or an unknown id gives a 404
        $record = User::staff()->with('roles.permissions')->findOrFail($staff);

        // Everything this person is allowed to do, from all their roles
        $permissions = $record->roles
            ->flatMap(fn ($role) => $role->permissions)
            ->pluck('name')
            ->unique()
            ->sort()
            ->values();

        return response()->json([
            'data' => array_merge((new AdminStaffResource($record))->resolve(), [
                'permissions' => $permissions,
            ]),
        ]);
    }

    // POST /api/v1/admin/staff  (needs staff.manage)
    public function store(StoreStaffRequest $request, StaffService $staffService): JsonResponse
    {
        $user = $staffService->create($request->user(), $request->validated());

        return response()->json([
            'message' => 'Staff account created',
            'data' => new AdminStaffResource($user->load('roles')),
        ], 201);
    }

    // PATCH /api/v1/admin/staff/{staff}  (needs staff.manage)
    public function update(UpdateStaffRequest $request, StaffService $staffService, int $staff): JsonResponse
    {
        $user = $staffService->update($request->user(), $staff, $request->validated());

        return response()->json([
            'message' => 'Staff account updated',
            'data' => new AdminStaffResource($user->load('roles')),
        ]);
    }

    // POST /api/v1/admin/staff/{staff}/reset-password  (needs staff.manage)
    public function resetPassword(ResetStaffPasswordRequest $request, StaffService $staffService, int $staff): JsonResponse
    {
        $staffService->resetPassword($request->user(), $staff, $request->validated('password'));

        return response()->json([
            'message' => 'Password reset. The staff member was signed out everywhere.',
        ]);
    }
}
