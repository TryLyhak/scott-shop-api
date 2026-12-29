<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\FlashSale;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Free delivery is decided from the subtotal AFTER flash sales and BEFORE the coupon,
// so a coupon never takes free delivery away. (Seeded zone: Phnom Penh, $1.50, free from $50.)
class FreeDeliveryBeforeCouponTest extends TestCase
{
    private function coupon(array $attributes): Coupon
    {
        return Coupon::create(array_merge(['is_active' => true], $attributes));
    }

    private function quote(User $customer, ?string $code = null): array
    {
        $address = $customer->addresses()->first() ?? $this->makeAddress($customer);
        Sanctum::actingAs($customer);

        $query = "address_id={$address->id}".($code ? "&coupon_code={$code}" : '');

        return $this->getJson("/api/v1/delivery/quote?{$query}")->assertOk()->json('data');
    }

    private function checkout(User $customer, ?string $code = null): array
    {
        $address = $customer->addresses()->first() ?? $this->makeAddress($customer);
        Sanctum::actingAs($customer);

        return $this->postJson('/api/v1/checkout', $this->withExpectedTotal($customer, array_filter([
            'address_id' => $address->id,
            'payment_method' => 'cod',
            'coupon_code' => $code,
            'idempotency_key' => Str::random(24),
        ])))->assertCreated()->json('data');
    }

    public function test_a_50_dollar_cart_with_a_3_dollar_coupon_keeps_free_delivery(): void
    {
        $customer = $this->makeCustomer();
        $this->putInCart($customer, $this->makeProduct(['price' => 50]), 1);
        $this->coupon(['code' => 'THREE', 'type' => 'fixed', 'value' => 3]);

        $quote = $this->quote($customer, 'THREE');
        $this->assertTrue($quote['delivery']['is_free']);
        $this->assertEquals(0, $quote['delivery']['fee']);
        $this->assertEquals(3, $quote['discount']['amount']);
        $this->assertEquals(47, $quote['total']);

        // The checkout charges exactly what the quote said
        $order = $this->checkout($customer, 'THREE');
        $this->assertEquals(0, $order['delivery_fee']);
        $this->assertEquals(3, $order['discount_total']);
        $this->assertEquals(47, $order['total']);
    }

    public function test_a_cart_under_the_minimum_still_pays_delivery_with_or_without_a_coupon(): void
    {
        $customer = $this->makeCustomer();
        $this->putInCart($customer, $this->makeProduct(['price' => 49]), 1);
        $this->coupon(['code' => 'THREE', 'type' => 'fixed', 'value' => 3]);

        $quote = $this->quote($customer, 'THREE');
        $this->assertFalse($quote['delivery']['is_free']);
        $this->assertEquals(1.5, $quote['delivery']['fee']);
        $this->assertEquals(1, $quote['delivery']['amount_to_free_delivery']);
        $this->assertEquals(47.5, $quote['total']);
    }

    public function test_free_delivery_uses_the_flash_price(): void
    {
        // $60 normally, $45 during a 25% flash sale: under $50, so delivery is paid
        $product = $this->makeProduct(['price' => 60]);
        $sale = FlashSale::create([
            'name' => 'Flash',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'is_active' => true,
        ]);
        $sale->items()->create(['product_id' => $product->id, 'discount_type' => 'percent', 'discount_value' => 25]);

        $customer = $this->makeCustomer();
        $this->putInCart($customer, $product, 1);

        $quote = $this->quote($customer);
        $this->assertEquals(45, $quote['subtotal']);
        $this->assertFalse($quote['delivery']['is_free']);

        $order = $this->checkout($customer);
        $this->assertEquals(1.5, $order['delivery_fee']);
        $this->assertEquals(46.5, $order['total']);
    }

    public function test_the_quote_explains_the_cap_of_a_percent_coupon(): void
    {
        $customer = $this->makeCustomer();
        $this->putInCart($customer, $this->makeProduct(['price' => 50]), 1);
        $this->coupon(['code' => 'CAPPED', 'type' => 'percent', 'value' => 20, 'max_discount' => 5]);
        $this->coupon(['code' => 'ROOMY', 'type' => 'percent', 'value' => 20, 'max_discount' => 50]);
        $this->coupon(['code' => 'NOCAP', 'type' => 'percent', 'value' => 10]);

        // 20% of $50 = $10, but the cap is $5
        $capped = $this->quote($customer, 'CAPPED')['discount'];
        $this->assertSame('percent', $capped['type']);
        $this->assertEquals(20, $capped['value']);
        $this->assertEquals(5, $capped['max_discount']);
        $this->assertEquals(5, $capped['amount']);
        $this->assertTrue($capped['capped']);

        // A cap that is not reached
        $roomy = $this->quote($customer, 'ROOMY')['discount'];
        $this->assertEquals(10, $roomy['amount']);
        $this->assertFalse($roomy['capped']);

        // No cap at all
        $noCap = $this->quote($customer, 'NOCAP')['discount'];
        $this->assertNull($noCap['max_discount']);
        $this->assertFalse($noCap['capped']);
    }
}
