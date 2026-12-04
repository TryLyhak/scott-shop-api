<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthTest extends TestCase
{
    private function registrationData(array $overrides = []): array
    {
        return array_merge([
            'name'                  => 'New Customer',
            'email'                 => 'new@test.com',
            'password'              => 'Password123',
            'password_confirmation' => 'Password123',
        ], $overrides);
    }

    public function test_a_visitor_can_register_and_becomes_a_customer(): void
    {
        $response = $this->postJson('/api/v1/auth/register', $this->registrationData());

        $response->assertCreated()
            ->assertJsonStructure(['message', 'user' => ['id', 'name', 'email'], 'token'])
            ->assertJsonMissingPath('user.password'); // the password never comes back

        $user = User::where('email', 'new@test.com')->firstOrFail();

        $this->assertTrue($user->hasRole('customer'));
        $this->assertFalse($user->hasRole('super_admin'));
    }

    public function test_registering_with_a_used_email_is_refused(): void
    {
        $this->makeCustomer(['email' => 'new@test.com']);

        $this->postJson('/api/v1/auth/register', $this->registrationData())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_the_two_passwords_must_match(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registrationData(['password_confirmation' => 'Different123']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_the_password_is_stored_hashed(): void
    {
        $this->postJson('/api/v1/auth/register', $this->registrationData())->assertCreated();

        $stored = User::where('email', 'new@test.com')->value('password');

        $this->assertNotSame('Password123', $stored);
        $this->assertTrue(Hash::check('Password123', $stored));
    }

    public function test_a_customer_can_log_in(): void
    {
        $this->makeCustomer(['email' => 'customer@test.com', 'password' => 'Password123']);

        $this->postJson('/api/v1/auth/login', ['email' => 'customer@test.com', 'password' => 'Password123'])
            ->assertOk()
            ->assertJsonStructure(['message', 'user' => ['id', 'email'], 'token']);
    }

    public function test_a_wrong_password_and_an_unknown_email_give_the_same_answer(): void
    {
        $this->makeCustomer(['email' => 'customer@test.com', 'password' => 'Password123']);

        // The same message for both, so nobody can find out which emails exist
        $this->postJson('/api/v1/auth/login', ['email' => 'customer@test.com', 'password' => 'wrong-password'])
            ->assertUnauthorized()
            ->assertJson(['message' => 'Invalid email or password']);

        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@test.com', 'password' => 'Password123'])
            ->assertUnauthorized()
            ->assertJson(['message' => 'Invalid email or password']);
    }

    public function test_a_disabled_account_cannot_log_in(): void
    {
        $this->makeCustomer(['email' => 'customer@test.com', 'password' => 'Password123', 'is_active' => false]);

        $this->postJson('/api/v1/auth/login', ['email' => 'customer@test.com', 'password' => 'Password123'])
            ->assertForbidden();
    }

    public function test_login_is_limited_to_five_attempts_a_minute(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'nobody@test.com', 'password' => 'wrong'])
                ->assertUnauthorized();
        }

        // The sixth attempt is blocked, even before the password is checked
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@test.com', 'password' => 'wrong'])
            ->assertStatus(429);
    }

    public function test_me_shows_the_roles_and_permissions_of_a_customer(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('roles', ['customer'])
            ->assertJsonPath('permissions', []);
    }

    public function test_me_shows_every_permission_of_the_super_admin(): void
    {
        Sanctum::actingAs($this->makeStaff('super_admin'));

        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('roles', ['super_admin'])
            ->assertJsonCount(Permission::count(), 'permissions');
    }

    public function test_me_needs_a_token(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_logging_out_deletes_the_token(): void
    {
        $token = $this->makeCustomer()->createToken('auth-token')->plainTextToken;
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }
}
