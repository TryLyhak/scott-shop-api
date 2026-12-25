<?php

namespace Tests\Feature;

use App\Models\Category;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// S3: a value the database cannot store gets a clear 422 on its field, never a 500.
class ValidationLimitsTest extends TestCase
{
    private function addressBody(array $overrides = []): array
    {
        return array_merge([
            'label' => 'Home',
            'recipient_name' => 'Dara',
            'phone' => '012 345 678',
            'province' => 'Phnom Penh',
            'address_line' => 'Street 1',
        ], $overrides);
    }

    public function test_an_address_line_longer_than_255_characters_gets_a_422(): void
    {
        $customer = $this->makeCustomer();
        Sanctum::actingAs($customer);
        $long = str_repeat('a', 256);

        $this->postJson('/api/v1/addresses', $this->addressBody(['address_line' => $long]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address_line' => '255']);

        // 255 is fine
        $id = $this->postJson('/api/v1/addresses', $this->addressBody(['address_line' => str_repeat('a', 255)]))
            ->assertCreated()->json('data.id');

        // An edit has the same limit
        $this->patchJson("/api/v1/addresses/{$id}", ['address_line' => $long])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address_line']);
    }

    public function test_every_request_that_saves_a_phone_refuses_more_than_20_characters(): void
    {
        $phone = str_repeat('1', 21);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Dara', 'email' => 'dara@test.com', 'phone' => $phone,
            'password' => 'Password123', 'password_confirmation' => 'Password123',
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone']);

        Sanctum::actingAs($this->makeCustomer());
        $this->patchJson('/api/v1/auth/me', ['phone' => $phone])
            ->assertUnprocessable()->assertJsonValidationErrors(['phone']);
        $this->postJson('/api/v1/addresses', $this->addressBody(['phone' => $phone]))
            ->assertUnprocessable()->assertJsonValidationErrors(['phone']);

        $admin = $this->makeStaff('super_admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/admin/staff', [
            'name' => 'Sok', 'email' => 'sok@test.com', 'phone' => $phone,
            'password' => 'Password1234', 'roles' => ['order_staff'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
        $this->patchJson('/api/v1/admin/staff/'.$this->makeStaff('order_staff')->id, ['phone' => $phone])
            ->assertUnprocessable()->assertJsonValidationErrors(['phone']);
    }

    public function test_product_stock_fields_have_a_maximum(): void
    {
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $category = Category::create(['name' => 'Phones', 'slug' => 'phones-limits']);
        $tooMuch = 5_000_000_000; // above what the database column can hold

        $this->postJson('/api/v1/admin/products', [
            'category_id' => $category->id, 'name' => 'Big Stock', 'price' => 10,
            'stock_quantity' => $tooMuch, 'low_stock_threshold' => $tooMuch,
        ])->assertUnprocessable()->assertJsonValidationErrors(['stock_quantity', 'low_stock_threshold']);

        $product = $this->makeProduct();
        $this->patchJson("/api/v1/admin/products/{$product->id}", ['low_stock_threshold' => $tooMuch])
            ->assertUnprocessable()->assertJsonValidationErrors(['low_stock_threshold']);

        // An option already had its maximum: it must stay
        $withOptions = $this->makeProduct(['has_variants' => true, 'stock_quantity' => 0]);
        $this->postJson("/api/v1/admin/products/{$withOptions->id}/variants", [
            'sku' => 'BIG-1', 'stock_quantity' => $tooMuch, 'attribute_value_ids' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors(['stock_quantity']);
    }
}
