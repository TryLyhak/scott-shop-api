<?php

namespace Tests\Feature;

use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// S1: every limited route group has its OWN named counter. (A plain "throttle:60,1"
//     shares one counter per user across every route that uses it.)
// S2: login is limited per IP address AND per email address.
// SEC-02: every route that checks the current password shares one counter.
class NamedRateLimitTest extends TestCase
{
    public function test_the_compare_list_does_not_use_up_the_recently_viewed_limit(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);
        $product = $this->makeProduct();

        // 60 adds to the compare list (its own limit: 60 a minute)
        for ($i = 1; $i <= 60; $i++) {
            $this->assertNotSame(429, $this->postJson("/api/v1/compare/{$product->id}")->status());
        }
        $this->postJson("/api/v1/compare/{$product->id}")->assertTooManyRequests();

        // Recently viewed and the product lookup still work: they have their own counters
        $this->postJson("/api/v1/recently-viewed/{$product->id}")->assertSuccessful();
        $this->getJson("/api/v1/products/lookup?ids={$product->id}")->assertOk();
    }

    public function test_the_two_merges_have_separate_counters(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        for ($i = 1; $i <= 10; $i++) {
            $this->assertNotSame(429, $this->postJson('/api/v1/compare/merge', ['product_ids' => []])->status());
        }
        $this->postJson('/api/v1/compare/merge', ['product_ids' => []])->assertTooManyRequests();

        $this->assertNotSame(429, $this->postJson('/api/v1/recently-viewed/merge', ['product_ids' => []])->status());
    }

    public function test_login_is_also_limited_per_email_from_many_ip_addresses(): void
    {
        $this->makeCustomer(['email' => 'target@test.com']);

        // 10 wrong passwords for one account, each from a different IP address
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.5.{$i}"])
                ->postJson('/api/v1/auth/login', ['email' => 'target@test.com', 'password' => 'wrong'])
                ->assertUnauthorized();
        }

        // The 11th try for that email is refused, even from a new IP, with the usual 429 answer
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.5.99'])
            ->postJson('/api/v1/auth/login', ['email' => 'TARGET@test.com ', 'password' => 'wrong'])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', 'Too Many Attempts.');

        // Another account from that IP is not blocked
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.5.99'])
            ->postJson('/api/v1/auth/login', ['email' => 'someone@test.com', 'password' => 'wrong'])
            ->assertUnauthorized();
    }

    public function test_an_email_sent_as_a_list_gets_a_422_not_a_500(): void
    {
        // The limits read the email BEFORE validation: a list must not crash them
        $this->postJson('/api/v1/auth/login', ['email' => ['x'], 'password' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->postJson('/api/v1/auth/forgot-password', ['email' => ['x']])
            ->assertUnprocessable()->assertJsonValidationErrors(['email']);
    }

    public function test_login_keeps_its_limit_per_ip_address(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => "person{$i}@test.com", 'password' => 'wrong'])
                ->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'person6@test.com', 'password' => 'wrong'])
            ->assertTooManyRequests();
    }

    public function test_guessing_the_password_on_the_profile_and_password_routes_shares_five_tries_a_minute(): void
    {
        $customer = $this->makeCustomer(['email' => 'dara@test.com', 'password' => 'Correct123']);
        Sanctum::actingAs($customer);
        $profile = ['name' => 'Dara', 'email' => 'dara@test.com'];

        // 3 wrong passwords on the profile route, 2 on the password route
        foreach (['Wrong1', 'Wrong2', 'Wrong3'] as $guess) {
            $this->patchJson('/api/v1/auth/me', $profile + ['current_password' => $guess])
                ->assertUnprocessable()->assertJsonValidationErrors(['current_password']);
        }
        foreach (['Wrong4', 'Wrong5'] as $guess) {
            $this->patchJson('/api/v1/auth/password', [
                'current_password' => $guess, 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123',
            ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']);
        }

        // The 6th try is refused on both routes, even with the right password
        $this->patchJson('/api/v1/auth/me', $profile + ['current_password' => 'Correct123'])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
        $this->patchJson('/api/v1/auth/password', [
            'current_password' => 'Correct123', 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123',
        ])->assertTooManyRequests();

        // Another customer is not blocked
        Sanctum::actingAs($this->makeCustomer(['email' => 'sok@test.com', 'password' => 'Correct123']));
        $this->patchJson('/api/v1/auth/me', ['name' => 'Sok', 'email' => 'new-sok@test.com', 'current_password' => 'Correct123'])
            ->assertOk();
    }

    public function test_profile_changes_without_a_password_are_not_limited(): void
    {
        $customer = $this->makeCustomer(['email' => 'dara@test.com', 'password' => 'Correct123']);
        Sanctum::actingAs($customer);
        $profile = ['name' => 'Dara', 'email' => 'dara@test.com'];

        // The app saves the language with this route: switching it often must keep working
        for ($i = 1; $i <= 10; $i++) {
            $this->patchJson('/api/v1/auth/me', $profile + ['language' => $i % 2 === 0 ? 'en' : 'km'])->assertOk();
        }

        // ...and those 10 changes did not use up the password tries
        $this->patchJson('/api/v1/auth/me', $profile + ['current_password' => 'Wrong1'])->assertUnprocessable();
    }
}
