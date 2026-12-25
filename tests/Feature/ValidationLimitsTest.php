<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\FlashSale;
use App\Models\PromotionalBanner;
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

    // ---- API-03: MySQL stores these dates in TIMESTAMP columns (1970 to January 2038) ----

    private const DATE_MESSAGE = 'Choose a date from 1970 to 2037.';

    public function test_a_coupon_date_the_database_cannot_store_gets_a_422(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $coupon = ['code' => 'DATES', 'type' => 'fixed', 'value' => 1];

        $this->postJson('/api/v1/admin/coupons', $coupon + ['expires_at' => '2040-01-01T00:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors(['expires_at' => self::DATE_MESSAGE]);
        $this->postJson('/api/v1/admin/coupons', $coupon + ['starts_at' => '1960-01-01T00:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors(['starts_at' => self::DATE_MESSAGE]);
        // Only digits: Laravel would read it as a number of seconds, thousands of years from now
        $this->postJson('/api/v1/admin/coupons', $coupon + ['expires_at' => '20300101000000'])
            ->assertUnprocessable()->assertJsonValidationErrors(['expires_at' => self::DATE_MESSAGE]);
        $this->assertSame(0, Coupon::count());

        // The last day that fits is fine, and an edit has the same limit
        $id = $this->postJson('/api/v1/admin/coupons', $coupon + ['expires_at' => '2037-12-31T23:59:00Z'])
            ->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/admin/coupons/{$id}", $coupon + ['expires_at' => '2038-01-01T00:00:00Z'])
            ->assertUnprocessable()->assertJsonValidationErrors(['expires_at' => self::DATE_MESSAGE]);
        $this->assertSame('2037-12-31 23:59:00', Coupon::findOrFail($id)->expires_at->format('Y-m-d H:i:s'));
    }

    public function test_a_flash_sale_date_the_database_cannot_store_gets_a_422(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $sale = [
            'name' => 'Far away', 'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => '2037-12-31T23:59:00Z',
            'products' => [['product_id' => $this->makeProduct()->id, 'discount_type' => 'percent', 'discount_value' => 10]],
        ];

        $this->postJson('/api/v1/admin/flash-sales', ['ends_at' => '2040-01-01T00:00:00Z'] + $sale)
            ->assertUnprocessable()->assertJsonValidationErrors(['ends_at' => self::DATE_MESSAGE]);
        $this->postJson('/api/v1/admin/flash-sales', ['starts_at' => '1960-01-01T00:00:00Z'] + $sale)
            ->assertUnprocessable()->assertJsonValidationErrors(['starts_at' => self::DATE_MESSAGE]);
        $this->assertSame(0, FlashSale::count());

        $this->postJson('/api/v1/admin/flash-sales', $sale)->assertCreated();
    }

    public function test_a_banner_date_the_database_cannot_store_gets_a_422(): void
    {
        Sanctum::actingAs($this->makeStaff('store_manager'));
        $banner = PromotionalBanner::create(['title' => 'Dates', 'image_path' => 'banners/x.jpg', 'is_active' => false]);
        $url = "/api/v1/admin/banners/{$banner->id}";

        $this->patchJson($url, ['ends_at' => '2040-01-01T00:00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['ends_at' => self::DATE_MESSAGE]);
        // The message is translated
        $this->patchJson($url, ['starts_at' => '1960-01-01T00:00'], ['Accept-Language' => 'km'])
            ->assertUnprocessable()->assertJsonValidationErrors(['starts_at' => 'សូមជ្រើសរើសកាលបរិច្ឆេទពីឆ្នាំ 1970 ដល់ 2037។']);
        $this->assertNull($banner->fresh()->ends_at);

        // 23:59 in Phnom Penh is 16:59 in UTC
        $this->patchJson($url, ['ends_at' => '2037-12-31T23:59'])->assertOk();
        $this->assertSame('2037-12-31 16:59:00', $banner->fresh()->ends_at->format('Y-m-d H:i:s'));
    }
}
