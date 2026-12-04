<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileSecurityTest extends TestCase
{
    public function test_a_customer_cannot_change_protected_fields_through_the_profile_route(): void
    {
        $customer = $this->makeCustomer(['email' => 'me@test.com', 'password' => 'Password123']);
        $storedHash = $customer->password;
        $verifiedAt = $customer->email_verified_at;

        Sanctum::actingAs($customer);

        $response = $this->patchJson('/api/v1/auth/me', [
            'name'                  => 'Changed Name',
            'email'                 => 'me@test.com',
            // None of these may ever work from the profile route
            'is_active'             => false,
            'password'              => 'Hacked12345',
            'password_confirmation' => 'Hacked12345',
            'email_verified_at'     => null,
            'roles'                 => ['super_admin'],
            'role'                  => 'super_admin',
            'role_id'               => 1,
            'permissions'           => ['settings.manage'],
        ]);

        // The server either ignores the extra fields (200) or refuses them (422). Both are safe.
        $this->assertContains($response->status(), [200, 422]);

        $fresh = $customer->fresh();
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertSame($storedHash, $fresh->password);
        $this->assertTrue(Hash::check('Password123', $fresh->password));
        $this->assertEquals($verifiedAt, $fresh->email_verified_at);
        $this->assertTrue($fresh->hasRole('customer'));
        $this->assertFalse($fresh->hasRole('super_admin'));
        $this->assertFalse($fresh->hasPermission('settings.manage'));
    }

    public function test_the_profile_route_only_changes_the_signed_in_user(): void
    {
        $me = $this->makeCustomer(['name' => 'Me', 'email' => 'me@test.com']);
        $other = $this->makeCustomer(['name' => 'Other Person', 'email' => 'other@test.com']);

        Sanctum::actingAs($me);

        // Naming another user in the request must change nothing about that user
        $this->patchJson('/api/v1/auth/me', [
            'id'      => $other->id,
            'user_id' => $other->id,
            'name'    => 'Renamed',
            'email'   => 'me@test.com',
        ])->assertSuccessful();

        $this->assertSame('Renamed', $me->fresh()->name);
        $this->assertSame('Other Person', $other->fresh()->name);
        $this->assertSame('other@test.com', $other->fresh()->email);
    }

    public function test_the_profile_response_never_contains_the_password(): void
    {
        $me = $this->makeCustomer(['email' => 'me@test.com']);

        Sanctum::actingAs($me);

        $response = $this->patchJson('/api/v1/auth/me', ['name' => 'Renamed', 'email' => 'me@test.com'])
            ->assertSuccessful();

        $this->assertStringNotContainsString($me->password, $response->getContent());
        $response->assertJsonMissingPath('user.password');
    }

    public function test_a_disabled_customer_cannot_keep_using_an_existing_token(): void
    {
        $customer = $this->makeCustomer();
        $token = $customer->createToken('auth-token')->plainTextToken;

        // The account is disabled after the token was created
        $customer->update(['is_active' => false]);

        $this->withToken($token)->getJson('/api/v1/cart')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/orders')->assertForbidden();
        $this->withToken($token)->patchJson('/api/v1/auth/me', ['name' => 'X'])->assertForbidden();
    }
}
