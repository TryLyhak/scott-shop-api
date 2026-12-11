<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Fixes from the step 35 security review (B5)
class SecurityHardeningTest extends TestCase
{
    // ---- #1 Changing the email needs the current password ----

    private function profile(User $user, array $changes): array
    {
        return array_merge(['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone], $changes);
    }

    public function test_a_new_email_needs_the_current_password(): void
    {
        $customer = $this->makeCustomer(['email' => 'dara@test.com']);
        Sanctum::actingAs($customer);

        $this->patchJson('/api/v1/auth/me', $this->profile($customer, ['email' => 'thief@test.com']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password' => __('shop.auth.current_password_required')]);

        $this->patchJson('/api/v1/auth/me', $this->profile($customer, [
            'email' => 'thief@test.com',
            'current_password' => 'not-my-password',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['current_password']);

        $this->assertSame('dara@test.com', $customer->fresh()->email);
    }

    public function test_other_changes_and_the_same_email_need_no_password(): void
    {
        $customer = $this->makeCustomer(['email' => 'dara@test.com']);
        Sanctum::actingAs($customer);

        // Same address, other capitals and spaces: not a change
        $this->patchJson('/api/v1/auth/me', $this->profile($customer, ['name' => 'Dara Sok', 'email' => ' Dara@Test.com']))
            ->assertOk()
            ->assertJsonPath('user.name', 'Dara Sok');
    }

    public function test_with_the_right_password_the_email_changes_and_other_devices_are_logged_out(): void
    {
        $customer = $this->makeCustomer(['email' => 'dara@test.com', 'password' => 'Password123']);
        $thisPhone = $customer->createToken('auth-token')->plainTextToken;
        $customer->createToken('auth-token'); // an old laptop
        $customer->createToken('auth-token'); // a shared computer

        $this->withToken($thisPhone)
            ->patchJson('/api/v1/auth/me', $this->profile($customer, [
                'email' => 'dara.new@test.com',
                'current_password' => 'Password123',
            ]))
            ->assertOk()
            ->assertJsonPath('user.email', 'dara.new@test.com')
            ->assertJsonMissingPath('user.current_password');

        // Only the token that made the change is left
        $this->assertSame(1, $customer->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($thisPhone)->getJson('/api/v1/auth/me')->assertOk();
    }

    // ---- #3 Customer passwords need a letter and a number ----

    public function test_a_customer_password_needs_letters_and_numbers(): void
    {
        foreach (['abcdefgh', '12345678', 'abc12'] as $weak) {
            $this->postJson('/api/v1/auth/register', [
                'name' => 'Dara',
                'email' => 'dara@test.com',
                'password' => $weak,
                'password_confirmation' => $weak,
            ])->assertUnprocessable()->assertJsonValidationErrors(['password']);
        }
        $this->assertDatabaseMissing('users', ['email' => 'dara@test.com']);
    }

    // ---- #4 Deactivated staff are stopped on every admin route ----

    public function test_a_deactivated_staff_token_is_refused_on_admin_routes(): void
    {
        $manager = $this->makeStaff('store_manager');
        $token = $manager->createToken('auth-token')->plainTextToken;
        $manager->update(['is_active' => false]);

        $this->withToken($token)->getJson('/api/v1/admin/orders')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/admin/chat/agents')->assertForbidden();
    }

    // ---- #5 Expired rows leave the database cache ----

    public function test_expired_cache_rows_are_deleted(): void
    {
        config(['cache.default' => 'database']);
        $now = now()->getTimestamp();
        DB::table('cache')->insert([
            ['key' => 'old-limit', 'value' => 'i:3;', 'expiration' => $now - 60],
            ['key' => 'live-limit', 'value' => 'i:1;', 'expiration' => $now + 600],
        ]);
        DB::table('cache_locks')->insert(['key' => 'old-lock', 'owner' => 'x', 'expiration' => $now - 60]);

        $this->artisan('cache:prune-expired')
            ->expectsOutput('Deleted 1 expired cache row(s) and 1 old lock(s).')
            ->assertSuccessful();

        $this->assertDatabaseMissing('cache', ['key' => 'old-limit']);
        $this->assertDatabaseHas('cache', ['key' => 'live-limit']);
    }

    public function test_cache_prune_does_nothing_for_other_cache_stores(): void
    {
        config(['cache.default' => 'array']);

        $this->artisan('cache:prune-expired')->assertSuccessful();
    }

    // ---- #6 The user is sent with an explicit list of fields ----

    public function test_the_user_has_only_the_listed_fields(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);

        $user = $this->getJson('/api/v1/auth/me')->assertOk()->json('user');

        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'email', 'phone', 'avatar', 'language', 'is_active', 'created_at'],
            array_keys($user),
        );
    }

    // ---- #7 % and _ in a search are plain text ----

    public function test_percent_and_underscore_in_a_search_are_not_wildcards(): void
    {
        $this->makeCustomer(['name' => 'Dara Sok', 'email' => 'dara@test.com']);
        $this->makeCustomer(['name' => 'Ana_Bo', 'email' => 'ana@test.com']);
        $this->makeCustomer(['name' => 'AnaXBo', 'email' => 'anax@test.com']);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        // Before: "%" matched every customer
        $this->getJson('/api/v1/admin/customers?search=%25')->assertOk()->assertJsonCount(0, 'data');

        // "_" is a real underscore, not "any one letter"
        $this->getJson('/api/v1/admin/customers?search=Ana_')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Ana_Bo');
    }

    // ---- #8 Customers see staff notes, never staff names ----

    public function test_customers_see_the_staff_note_but_not_the_staff_name(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct());
        $manager = $this->makeStaff('store_manager');
        $manager->update(['name' => 'Manager Sophea']);

        Sanctum::actingAs($manager);
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed', 'note' => 'Packed today'])
            ->assertOk();
        $this->postJson("/api/v1/admin/customers/{$customer->id}/loyalty/adjust", ['points' => 50, 'note' => 'Sorry for the delay'])
            ->assertSuccessful();

        Sanctum::actingAs($customer);
        $orderJson = $this->getJson("/api/v1/orders/{$order->id}")->assertOk();
        $this->assertContains('Packed today', array_column($orderJson->json('data.status_history'), 'note'));
        $this->assertStringNotContainsString('Manager Sophea', $orderJson->getContent());

        $loyaltyJson = $this->getJson('/api/v1/loyalty/transactions')->assertOk();
        $this->assertContains('Sorry for the delay', array_column($loyaltyJson->json('data'), 'note'));
        $this->assertStringNotContainsString('Manager Sophea', $loyaltyJson->getContent());
    }
}
