<?php

namespace Tests\Feature;

use App\Models\AttributeValue;
use App\Models\DeliveryZone;
use App\Models\FlashSale;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\Review;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// The API sends the Khmer names (and keys for system notes) the apps need to show a page in Khmer.
// English stays the saved record; the apps fall back to it when there is no Khmer text.
class KhmerNamesTest extends TestCase
{
    // ---- K3: the admin order timeline ----

    public function test_the_admin_timeline_sends_a_key_for_system_notes_and_keeps_staff_notes(): void
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());

        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->patchJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'confirmed', 'note' => 'Called the customer'])
            ->assertOk();

        $history = $this->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()->json('data.status_history');

        // "Order placed" is the system's own note: a key, no English sentence
        $this->assertSame('placed', $history[0]['note_key']);
        $this->assertNull($history[0]['note']);

        // A staff note is shown as written
        $this->assertNull($history[1]['note_key']);
        $this->assertSame('Called the customer', $history[1]['note']);
    }

    // ---- K8: the delivery zone's Khmer name ----

    public function test_the_quote_and_the_admin_order_send_the_zone_khmer_name(): void
    {
        DeliveryZone::where('name', 'Phnom Penh')->update(['name_km' => 'ភ្នំពេញ']);
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $this->putInCart($customer, $this->makeProduct(), 1);

        Sanctum::actingAs($customer);
        $this->getJson("/api/v1/delivery/quote?address_id={$address->id}")
            ->assertOk()
            ->assertJsonPath('data.delivery.zone', 'Phnom Penh')
            ->assertJsonPath('data.delivery.zone_km', 'ភ្នំពេញ');

        $order = $this->placeOrder($customer, $this->makeProduct());

        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.shipping.zone', 'Phnom Penh')
            ->assertJsonPath('data.shipping.zone_km', 'ភ្នំពេញ');
    }

    public function test_a_zone_without_a_khmer_name_sends_null(): void
    {
        DeliveryZone::where('name', 'Phnom Penh')->update(['name_km' => null]);
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct());

        Sanctum::actingAs($this->makeStaff('order_staff'));
        $this->getJson("/api/v1/admin/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.shipping.zone_km', null);
    }

    // ---- K9: the flash sale's Khmer name (admin only) ----

    public function test_staff_save_a_khmer_flash_sale_name_that_the_shop_does_not_show(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $product = $this->makeProduct(['name_km' => 'ផលិតផលសាកល្បង']);
        Sanctum::actingAs($this->makeStaff('store_manager'));

        $id = $this->postJson('/api/v1/admin/flash-sales', [
            'name' => 'Weekend Sale',
            'name_km' => 'លក់ពិសេសចុងសប្ដាហ៍',
            'starts_at' => '2026-12-10T00:00:00Z',
            'ends_at' => '2026-12-13T00:00:00Z',
            'products' => [['product_id' => $product->id, 'discount_type' => 'percent', 'discount_value' => 10]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.name_km', 'លក់ពិសេសចុងសប្ដាហ៍')
            ->assertJsonPath('data.products.0.name_km', 'ផលិតផលសាកល្បង')
            ->json('data.id');

        // It can be changed and cleared like any optional field
        $this->patchJson("/api/v1/admin/flash-sales/{$id}", ['name_km' => null])
            ->assertOk()
            ->assertJsonPath('data.name_km', null);
        $this->patchJson("/api/v1/admin/flash-sales/{$id}", ['name_km' => str_repeat('ក', 121)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name_km');

        // The shop keeps showing the English name only
        FlashSale::find($id)->update(['name_km' => 'លក់ពិសេសចុងសប្ដាហ៍']);
        $shop = $this->getJson('/api/v1/flash-sales/active')->assertOk()->json('data');
        $this->assertSame('Weekend Sale', $shop[0]['name']);
        $this->assertArrayNotHasKey('name_km', $shop[0]);
    }

    // ---- Product names in the admin lists ----

    public function test_the_dashboard_sends_khmer_product_names(): void
    {
        $product = $this->makeProduct(['name' => 'Lamp', 'name_km' => 'ចង្កៀង', 'stock_quantity' => 2, 'low_stock_threshold' => 5]);
        $this->placeOrder($this->makeCustomer(), $product);
        $plain = $this->makeProduct(['name' => 'Mug', 'stock_quantity' => 1, 'low_stock_threshold' => 5]);

        // An option that is running low: the Khmer label uses the Khmer values (English when missing)
        $variantProduct = $this->makeProduct(['name' => 'Shirt', 'name_km' => 'អាវ', 'has_variants' => true, 'stock_quantity' => 0, 'low_stock_threshold' => 5]);
        $colour = ProductAttribute::firstOrCreate(['slug' => 'colour-test'], ['name' => 'Colour']);
        $red = AttributeValue::create(['attribute_id' => $colour->id, 'value' => 'Red', 'value_km' => 'ក្រហម']);
        $size = AttributeValue::create(['attribute_id' => $colour->id, 'value' => 'XL']);
        $variant = ProductVariant::create(['product_id' => $variantProduct->id, 'sku' => 'SH-1', 'stock_quantity' => 0, 'is_active' => true]);
        $variant->values()->attach([$red->id, $size->id]);

        Sanctum::actingAs($this->makeStaff('store_manager'));
        $data = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

        $low = collect($data['low_stock_items']);
        $this->assertSame('ចង្កៀង', $low->firstWhere('name', 'Lamp')['name_km']);
        $this->assertNull($low->firstWhere('name', 'Mug')['name_km']);
        $this->assertSame('អាវ (ក្រហម / XL)', $low->firstWhere('sku', 'SH-1')['name_km']);
        $this->assertSame($plain->id, $low->firstWhere('name', 'Mug')['id']);

        $this->assertSame('ចង្កៀង', collect($data['best_sellers'])->firstWhere('product_id', $product->id)['name_km']);
    }

    public function test_stock_reviews_and_variants_send_khmer_names(): void
    {
        $product = $this->makeProduct(['name_km' => 'ចង្កៀង', 'has_variants' => true]);
        $size = ProductAttribute::firstOrCreate(['slug' => 'size-test'], ['name' => 'Size', 'name_km' => 'ទំហំ']);
        $medium = AttributeValue::create(['attribute_id' => $size->id, 'value' => 'M', 'value_km' => 'មធ្យម']);
        $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => 'LMP-M', 'stock_quantity' => 3, 'is_active' => true]);
        $variant->values()->attach($medium->id);

        Review::create([
            'product_id' => $product->id,
            'user_id' => $this->makeCustomer()->id,
            'rating' => 5,
            'title' => 'Great',
            'comment' => 'Loved it',
            'status' => 'approved',
        ]);

        Sanctum::actingAs($this->makeStaff('store_manager'));

        $this->postJson("/api/v1/admin/products/{$product->id}/stock-adjustments", [
            'variant_id' => $variant->id, 'change' => 2, 'expected_quantity' => 3, 'reason' => 'Count',
        ])->assertCreated()->assertJsonPath('data.product.name_km', 'ចង្កៀង');
        $this->getJson('/api/v1/admin/stock-movements')->assertOk()->assertJsonPath('data.0.product.name_km', 'ចង្កៀង');

        $this->getJson('/api/v1/admin/reviews')->assertOk()->assertJsonPath('data.0.product.name_km', 'ចង្កៀង');

        $this->getJson("/api/v1/admin/products/{$product->id}/variants")
            ->assertOk()
            ->assertJsonPath('data.0.options.0.attribute_km', 'ទំហំ')
            ->assertJsonPath('data.0.options.0.value_km', 'មធ្យម');
    }
}
