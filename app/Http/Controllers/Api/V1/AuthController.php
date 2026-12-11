<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    // POST /api/v1/auth/register
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'language' => $data['language'] ?? 'en',
            'password' => $data['password'],
        ]);

        // Every new account is a customer, never an admin
        $customerRole = Role::where('name', 'customer')->firstOrFail();
        $user->roles()->attach($customerRole);

        $token = $user->createToken('auth-token')->plainTextToken;

        return response()->json([
            'message' => __('shop.auth.registered'),
            'user' => new UserResource($user),
            'token' => $token,
        ], 201);
    }

    // POST /api/v1/auth/login
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::where('email', $request->email)->first();

        // Same message for "wrong email" and "wrong password",
        // so attackers cannot find out which emails exist
        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json(['message' => __('shop.auth.invalid')], 401);
        }

        // Disabled accounts cannot log in
        if (! $user->is_active) {
            return response()->json(['message' => __('shop.auth.disabled')], 403);
        }

        $token = $user->createToken('auth-token')->plainTextToken;

        return response()->json([
            'message' => __('shop.auth.logged_in'),
            'user' => new UserResource($user),
            'token' => $token,
        ]);
    }

    // GET /api/v1/auth/me  (needs a valid token)
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        // Load the user's roles together with each role's permissions
        $roles = $user->roles()->with('permissions')->get();

        return response()->json([
            'user' => new UserResource($user),
            'roles' => $roles->pluck('name'),
            // All permission names from all roles, without duplicates
            'permissions' => $roles->pluck('permissions')->flatten()->pluck('name')->unique()->values(),
        ]);
    }

    // PATCH /api/v1/auth/me (needs a valid token)
    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        // current_password is only checked, never saved
        $user->fill($request->safe()->except('current_password'))->save();

        // A new email: log out every OTHER device (this one keeps working)
        if ($user->wasChanged('email')) {
            $current = $user->currentAccessToken();
            $user->tokens()
                ->when($current instanceof PersonalAccessToken, fn ($tokens) => $tokens->whereKeyNot($current->getKey()))
                ->delete();
        }

        return response()->json([
            'message' => __('shop.auth.profile_updated'),
            'user' => new UserResource($user),
        ]);
    }

    // POST /api/v1/auth/logout  (needs a valid token)
    public function logout(Request $request): JsonResponse
    {
        // Delete only the token used for this request
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => __('shop.auth.logged_out')]);
    }
}
