<?php

namespace Tests\Feature;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// The language of the API's messages: Accept-Language "km" gives Khmer, anything else English
class LocaleTest extends TestCase
{
    // ---- Choosing the language ----

    public function test_without_a_header_the_messages_are_in_english(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('errors.email.0', 'The email field is required.');
    }

    public function test_khmer_validation_messages_use_the_khmer_field_names(): void
    {
        $this->withHeader('Accept-Language', 'km')
            ->postJson('/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'km')
            ->assertJsonPath('errors.email.0', 'សូមបំពេញ អ៊ីមែល។')
            ->assertJsonPath('errors.password.0', 'សូមបំពេញ ពាក្យសម្ងាត់។');
    }

    public function test_a_browser_style_header_with_a_region_and_weights_picks_khmer(): void
    {
        $this->withHeader('Accept-Language', 'km-KH,km;q=0.9,en;q=0.8')
            ->postJson('/api/v1/auth/login', [])
            ->assertHeader('Content-Language', 'km');
    }

    public function test_an_unsupported_language_falls_back_to_english(): void
    {
        $this->withHeader('Accept-Language', 'fr-FR')
            ->postJson('/api/v1/auth/login', [])
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('errors.email.0', 'The email field is required.');
    }

    public function test_the_language_of_one_request_does_not_leak_into_the_next(): void
    {
        $this->withHeader('Accept-Language', 'km')->postJson('/api/v1/auth/login', [])
            ->assertHeader('Content-Language', 'km');

        // A new request without the header is English again
        $this->withHeaders(['Accept-Language' => ''])
            ->postJson('/api/v1/auth/login', [])
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('errors.email.0', 'The email field is required.');
    }

    // ---- Our own messages ----

    public function test_a_failed_login_is_explained_in_khmer(): void
    {
        $this->makeCustomer(['email' => 'dara@example.com']);

        $this->withHeader('Accept-Language', 'km')
            ->postJson('/api/v1/auth/login', ['email' => 'dara@example.com', 'password' => 'wrong-password-1'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'អ៊ីមែល ឬពាក្យសម្ងាត់មិនត្រឹមត្រូវទេ');
    }

    public function test_the_custom_phone_message_is_in_khmer(): void
    {
        Sanctum::actingAs($this->makeCustomer());

        $this->withHeader('Accept-Language', 'km')
            ->postJson('/api/v1/addresses', [
                'label' => 'ផ្ទះ',
                'recipient_name' => 'Dara',
                'phone' => 'not a phone',
                'province' => 'Phnom Penh',
                'address_line' => 'St 123',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', 'សូមបញ្ចូលលេខទូរស័ព្ទឱ្យបានត្រឹមត្រូវ ឧទាហរណ៍ 012 345 678។');
    }

    public function test_a_coupon_error_in_the_quote_is_in_khmer(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct(['price' => 20]));
        Sanctum::actingAs($customer);

        $this->withHeader('Accept-Language', 'km')
            ->getJson("/api/v1/delivery/quote?address_id={$address->id}&coupon_code=NOPE")
            ->assertUnprocessable()
            ->assertJsonPath('errors.coupon_code.0', 'កូដគូប៉ុងនេះមិនត្រឹមត្រូវទេ។');
    }

    public function test_a_points_error_in_the_quote_is_in_khmer_with_its_number(): void
    {
        config(['loyalty.enabled' => true, 'loyalty.min_redeem' => 100]);

        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct(['price' => 20]));
        Sanctum::actingAs($customer);

        $this->withHeader('Accept-Language', 'km')
            ->getJson("/api/v1/delivery/quote?address_id={$address->id}&redeem_points=10")
            ->assertUnprocessable()
            ->assertJsonPath('errors.redeem_points.0', 'សូមប្រើយ៉ាងហោចណាស់ 100 ពិន្ទុ។');
    }

    public function test_a_stock_error_in_the_cart_is_in_khmer(): void
    {
        Sanctum::actingAs($this->makeCustomer());
        $product = $this->makeProduct(['stock_quantity' => 2]);

        $this->withHeader('Accept-Language', 'km')
            ->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 5])
            ->assertUnprocessable()
            ->assertJsonPath('errors.quantity.0', 'នៅសល់តែ 2 ក្នុងស្តុកប៉ុណ្ណោះ។');
    }

    public function test_a_checkout_problem_uses_the_khmer_product_name(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct(['name' => 'Blue Shirt', 'name_km' => 'អាវពណ៌ខៀវ', 'stock_quantity' => 5]);
        $this->putInCart($customer, $product, 2);

        // The stock runs out after the customer filled the cart
        $product->update(['stock_quantity' => 0]);
        Sanctum::actingAs($customer);

        $this->withHeader('Accept-Language', 'km')
            ->postJson('/api/v1/checkout', [
                'address_id' => $address->id,
                'payment_method' => 'cod',
                'expected_total' => 21.5,
                'idempotency_key' => Str::random(24),
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cart.0', 'អាវពណ៌ខៀវ អស់ពីស្តុកហើយ។');
    }

    public function test_the_same_checkout_problem_stays_english_without_the_header(): void
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $product = $this->makeProduct(['name' => 'Blue Shirt', 'name_km' => 'អាវពណ៌ខៀវ', 'stock_quantity' => 5]);
        $this->putInCart($customer, $product, 2);
        $product->update(['stock_quantity' => 0]);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/checkout', [
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'expected_total' => 21.5,
            'idempotency_key' => Str::random(24),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.cart.0', 'Blue Shirt is out of stock.');
    }

    // ---- The language files ----

    public function test_the_khmer_files_have_every_english_key(): void
    {
        foreach (['shop', 'validation', 'auth', 'pagination', 'passwords'] as $file) {
            // Empty lists (the English 'attributes' => []) hold no text, so they are left out
            $english = array_keys(array_filter(
                Arr::dot(require lang_path("en/{$file}.php")),
                fn ($value) => $value !== [],
            ));
            $khmer = array_keys(Arr::dot(require lang_path("km/{$file}.php")));

            // The Khmer validation file may name more fields (attributes) than the English one
            $missing = array_values(array_diff($english, $khmer));

            $this->assertSame([], $missing, "lang/km/{$file}.php is missing keys");
        }
    }
}
