<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UpdateProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_update_their_profile(): void
    {
        $user = User::factory()->create([
            'name' => 'Old Name',
            'email' => 'old@example.com',
            'phone' => null,
        ]);
        Sanctum::actingAs($user);

        $response = $this->patchJson('/api/v1/auth/me', [
            'name' => 'New Name',
            'email' => 'new@example.com',
            'phone' => '+855 12 345 678',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('user.name', 'New Name')
            ->assertJsonPath('user.email', 'new@example.com')
            ->assertJsonPath('user.phone', '+855 12 345 678');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'New Name',
            'email' => 'new@example.com',
            'phone' => '+855 12 345 678',
        ]);
    }

    public function test_profile_email_must_be_unique(): void
    {
        $user = User::factory()->create();
        User::factory()->create(['email' => 'taken@example.com']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/me', [
            'name' => $user->name,
            'email' => 'taken@example.com',
            'phone' => $user->phone,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_profile_accepts_the_users_existing_email_address(): void
    {
        $user = User::factory()->create(['email' => 'current@example.com']);
        Sanctum::actingAs($user);

        $this->patchJson('/api/v1/auth/me', [
            'name' => 'Updated Name',
            'email' => 'current@example.com',
            'phone' => $user->phone,
        ])->assertOk()
            ->assertJsonPath('user.email', 'current@example.com');
    }

    public function test_profile_cannot_be_updated_without_authentication(): void
    {
        $this->patchJson('/api/v1/auth/me', [
            'name' => 'New Name',
            'email' => 'new@example.com',
            'phone' => null,
        ])->assertUnauthorized();
    }
}
