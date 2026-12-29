<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Too many requests = HTTP 429. Each limit has its own counter (see AppServiceProvider).
class RateLimitTest extends TestCase
{
    public function test_register_is_limited_to_five_a_minute_per_ip(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/register', [
                'name' => "Person {$i}",
                'email' => "person{$i}@test.com",
                'password' => 'Password123',
                'password_confirmation' => 'Password123',
            ])->assertCreated();
        }

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Person 6',
            'email' => 'person6@test.com',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ])->assertTooManyRequests()->assertHeader('Retry-After');

        $this->assertDatabaseMissing('users', ['email' => 'person6@test.com']);

        // Another computer (another IP address) can still register
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson('/api/v1/auth/register', [
                'name' => 'Person 7',
                'email' => 'person7@test.com',
                'password' => 'Password123',
                'password_confirmation' => 'Password123',
            ])->assertCreated();
    }

    public function test_register_and_login_have_separate_counters(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/v1/auth/register', ['email' => 'bad'])->assertUnprocessable();
        }

        // Five registrations used up "register", not "login"
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@test.com', 'password' => 'wrong'])
            ->assertUnauthorized();
    }

    public function test_chat_messages_do_not_use_up_the_checkout_and_quote_limits(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);

        for ($i = 1; $i <= 20; $i++) {
            $this->postJson('/api/v1/chat/messages', ['body' => "Message {$i}"])->assertCreated();
        }
        $this->postJson('/api/v1/chat/messages', ['body' => 'One too many'])->assertTooManyRequests();

        // Before named limits, these shared the chat's counter and answered 429 here
        $this->postJson('/api/v1/checkout', [])->assertUnprocessable();
        $this->getJson('/api/v1/delivery/quote')->assertUnprocessable();
    }

    public function test_writing_reviews_is_limited_to_ten_a_minute(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct();
        Sanctum::actingAs($customer);

        // Refused (no delivered order), but every try still counts
        for ($i = 1; $i <= 10; $i++) {
            $response = $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 5, 'body' => 'Great']);
            $this->assertNotSame(429, $response->status());
        }

        $this->postJson("/api/v1/products/{$product->id}/reviews", ['rating' => 5, 'body' => 'Great'])
            ->assertTooManyRequests();
    }

    public function test_the_payment_callback_is_limited_to_sixty_a_minute_per_ip(): void
    {
        // Wrongly signed confirmations: refused, but they count
        for ($i = 1; $i <= 60; $i++) {
            $this->assertNotSame(429, $this->sendConfirmation(['reference' => 'X'], ['signature' => 'bad'])->status());
        }

        $this->sendConfirmation(['reference' => 'X'], ['signature' => 'bad'])->assertTooManyRequests();
    }

    // ---- Coupon guessing ----

    private function quote(User $customer, string $code): TestResponse
    {
        Sanctum::actingAs($customer);
        $address = $customer->addresses()->first() ?? $this->makeAddress($customer);

        return $this->getJson("/api/v1/delivery/quote?address_id={$address->id}&coupon_code={$code}");
    }

    private function customerWithCart(): User
    {
        $customer = $this->makeCustomer();
        $this->putInCart($customer, $this->makeProduct(['price' => 50]), 2);

        return $customer;
    }

    public function test_ten_unknown_coupon_codes_block_coupon_checks_for_fifteen_minutes(): void
    {
        Coupon::create(['code' => 'WELCOME10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $customer = $this->customerWithCart();

        for ($i = 1; $i <= 10; $i++) {
            $this->quote($customer, "GUESS{$i}")->assertUnprocessable()->assertJsonValidationErrors(['coupon_code']);
        }

        // Now even the right code is refused: the guesser cannot learn which code works
        $this->quote($customer, 'WELCOME10')
            ->assertTooManyRequests()
            ->assertJsonPath('message', __('shop.coupon.too_many'))
            ->assertHeader('Retry-After');

        // A quote WITHOUT a coupon still works (address, delivery fee)
        $this->quote($customer, '')->assertOk();

        // 15 minutes later it works again
        $this->travel(16)->minutes();
        $this->quote($customer, 'WELCOME10')->assertOk()->assertJsonPath('data.discount.code', 'WELCOME10');
    }

    public function test_a_valid_coupon_checked_many_times_is_never_blocked(): void
    {
        Coupon::create(['code' => 'WELCOME10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $customer = $this->customerWithCart();

        // e.g. the customer changes the address or the points again and again
        for ($i = 1; $i <= 15; $i++) {
            $this->quote($customer, 'WELCOME10')->assertOk();
        }
    }

    public function test_coupon_guessing_with_many_accounts_is_blocked_by_ip(): void
    {
        $first = $this->customerWithCart();
        for ($i = 1; $i <= 10; $i++) {
            $this->quote($first, "GUESS{$i}")->assertUnprocessable();
        }

        // A second account on the same computer is blocked too
        $this->quote($this->customerWithCart(), 'GUESS11')->assertTooManyRequests();
    }

    public function test_unknown_codes_at_checkout_count_too(): void
    {
        $customer = $this->customerWithCart();
        $address = $this->makeAddress($customer);
        Sanctum::actingAs($customer);

        // The checkout limit is 10 a minute, the guess limit 10 per 15 minutes
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/v1/checkout', [
                'address_id' => $address->id,
                'payment_method' => 'cod',
                'expected_total' => 11.5,
                'idempotency_key' => "key-guess-{$i}-abcdefghijklmn",
                'coupon_code' => "GUESS{$i}",
            ])->assertUnprocessable();
        }

        $this->travel(2)->minutes(); // the checkout limit is over, the guess limit is not
        $this->quote($customer, 'ANYTHING')->assertTooManyRequests();
    }
}
