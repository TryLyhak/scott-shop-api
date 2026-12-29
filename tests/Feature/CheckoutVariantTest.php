<?php

namespace Tests\Feature;

use App\Http\Resources\OrderResource;
use App\Models\AttributeValue;
use App\Models\Order;
use App\Models\ProductAttribute;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\OrderService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CheckoutVariantTest extends TestCase
{
    // A T-shirt (price 20, product stock 0) with two variants:
    //   M: no own price, stock 10     L: price 30, sale price 25, stock 5
    private function makeVariantProduct(): array
    {
        $product = $this->makeProduct(['price' => 20, 'stock_quantity' => 0, 'has_variants' => true]);

        $size = ProductAttribute::firstOrCreate(['slug' => 'size'], ['name' => 'Size']);
        $valueM = AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => 'M']);
        $valueL = AttributeValue::firstOrCreate(['attribute_id' => $size->id, 'value' => 'L']);

        $medium = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'TS-M-' . $product->id,
            'price' => null,
            'sale_price' => null,
            'stock_quantity' => 10,
            'is_active' => true,
        ]);
        $medium->values()->attach($valueM->id);

        $large = ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'TS-L-' . $product->id,
            'price' => 30,
            'sale_price' => 25,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);
        $large->values()->attach($valueL->id);

        return [$product, $medium, $large];
    }

    private function checkout(User $customer): Order
    {
        [$order] = app(CheckoutService::class)->placeOrder($customer, $this->withExpectedTotal($customer, [
            'address_id'      => $this->makeAddress($customer)->id,
            'payment_method'  => 'cod',
            'idempotency_key' => (string) Str::uuid(),
        ]));

        return $order;
    }

    public function test_an_order_takes_stock_from_the_variant_and_keeps_a_snapshot(): void
    {
        [$product, $medium] = $this->makeVariantProduct();
        $customer = $this->makeCustomer();
        app(CartService::class)->addItem($customer, $product, 2, $medium->id);

        $order = $this->checkout($customer);
        $item = $order->items->first();

        $this->assertEquals(40, $order->subtotal);              // 2 x 20 (the product price)
        $this->assertSame($medium->id, $item->variant_id);
        $this->assertSame('TS-M-' . $product->id, $item->product_sku);
        $this->assertSame('M', $item->variant_options[0]['value']);
        $this->assertSame('Size', $item->variant_options[0]['attribute']);

        $this->assertSame(8, $medium->fresh()->stock_quantity); // 10 - 2
        $this->assertSame(0, $product->fresh()->stock_quantity); // the product's own stock is untouched
        $this->assertSame(0, $customer->cart->items()->count()); // the cart is empty
    }

    public function test_the_variant_price_is_used_and_old_orders_do_not_change(): void
    {
        [$product,, $large] = $this->makeVariantProduct();
        $customer = $this->makeCustomer();
        app(CartService::class)->addItem($customer, $product, 2, $large->id);

        $order = $this->checkout($customer);
        $this->assertEquals(50, $order->subtotal);              // 2 x 25 (the sale price of the variant)

        // Staff change the variant afterwards: the order keeps what was true at purchase time
        $large->update(['price' => 99, 'sale_price' => null, 'sku' => 'CHANGED']);

        $item = $order->items()->first();
        $this->assertEquals(25, $item->unit_price);
        $this->assertSame('TS-L-' . $product->id, $item->product_sku);
    }

    public function test_the_order_answer_includes_the_options(): void
    {
        [$product, $medium] = $this->makeVariantProduct();
        $customer = $this->makeCustomer();
        app(CartService::class)->addItem($customer, $product, 1, $medium->id);

        $order = $this->checkout($customer)->load('items');
        $data = (new OrderResource($order))->resolve();

        $this->assertSame($medium->id, $data['items'][0]['variant_id']);
        $this->assertSame('M', $data['items'][0]['variant_options'][0]['value']);
    }

    public function test_cancelling_an_order_puts_the_stock_back_into_the_variant(): void
    {
        [$product,, $large] = $this->makeVariantProduct();
        $customer = $this->makeCustomer();
        app(CartService::class)->addItem($customer, $product, 3, $large->id);
        $order = $this->checkout($customer);

        $this->assertSame(2, $large->fresh()->stock_quantity);  // 5 - 3

        app(OrderService::class)->cancelByCustomer($customer, $order->id);

        $this->assertSame(5, $large->fresh()->stock_quantity);
        $this->assertSame(0, $product->fresh()->stock_quantity);
    }

    public function test_checkout_is_refused_when_the_variant_stock_dropped(): void
    {
        [$product, $medium] = $this->makeVariantProduct();
        $customer = $this->makeCustomer();
        app(CartService::class)->addItem($customer, $product, 3, $medium->id);

        // Someone else bought most of the stock in the meantime
        $medium->update(['stock_quantity' => 1]);

        try {
            $this->checkout($customer);
            $this->fail('The checkout should have been refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cart', $e->errors());
            $this->assertStringContainsString('Only 1 of', $e->errors()['cart'][0]);
        }

        $this->assertSame(0, Order::count());
        $this->assertSame(1, $medium->fresh()->stock_quantity);
        $this->assertSame(1, $customer->cart->items()->count()); // the cart is kept
    }

    public function test_checkout_is_refused_for_an_inactive_variant(): void
    {
        [$product, $medium] = $this->makeVariantProduct();
        $customer = $this->makeCustomer();
        app(CartService::class)->addItem($customer, $product, 1, $medium->id);

        $medium->update(['is_active' => false]);

        $this->expectException(ValidationException::class);
        $this->checkout($customer);
    }

    public function test_cancelling_after_the_variant_was_deleted_does_not_touch_the_product_stock(): void
    {
        [$product,, $large] = $this->makeVariantProduct();
        $customer = $this->makeCustomer();
        app(CartService::class)->addItem($customer, $product, 2, $large->id);
        $order = $this->checkout($customer);

        $large->delete(); // the order line keeps its snapshot, and loses only the link

        $item = $order->items()->first();
        $this->assertNull($item->variant_id);
        $this->assertSame('L', $item->variant_options[0]['value']);

        app(OrderService::class)->cancelByCustomer($customer, $order->id);

        $this->assertSame(0, $product->fresh()->stock_quantity);
    }

    public function test_a_cart_with_a_simple_product_and_a_variant_works_together(): void
    {
        [$product, $medium] = $this->makeVariantProduct();
        $simple = $this->makeProduct(['price' => 10, 'stock_quantity' => 7]);
        $customer = $this->makeCustomer();

        app(CartService::class)->addItem($customer, $product, 1, $medium->id);
        app(CartService::class)->addItem($customer, $simple, 3);

        $order = $this->checkout($customer);

        $this->assertEquals(50, $order->subtotal);              // 20 + 3 x 10
        $this->assertSame(9, $medium->fresh()->stock_quantity);
        $this->assertSame(4, $simple->fresh()->stock_quantity);

        app(OrderService::class)->cancelByCustomer($customer, $order->id);

        $this->assertSame(10, $medium->fresh()->stock_quantity);
        $this->assertSame(7, $simple->fresh()->stock_quantity);
    }
}
