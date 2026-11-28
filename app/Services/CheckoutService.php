<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(private DeliveryService $delivery) {}

    // Returns [order, created]. "created" is false when this exact checkout was already processed.
    public function placeOrder(User $user, array $data): array
    {
        // Everything below succeeds together or is rolled back together
        return DB::transaction(function () use ($user, $data) {
            // 1. Lock this customer's cart: a second checkout at the same moment must wait
            $cart = Cart::where('user_id', $user->id)->lockForUpdate()->first();

            // 2. Was this exact request already processed? Then return that order.
            $existing = Order::where('user_id', $user->id)
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing) {
                return [$existing->load('items'), false];
            }

            // Only one of the customer's own addresses (anyone else's gives a 404)
            $address = $user->addresses()->findOrFail($data['address_id']);

            $items = $cart ? $cart->items()->get() : collect();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['cart' => ['Your cart is empty.']]);
            }

            // 3. Lock the product rows (in id order, which avoids deadlocks) and read the real stock
            $products = Product::whereIn('id', $items->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // 4. Check every line again, and collect all the problems
            $problems = [];
            foreach ($items as $item) {
                $product = $products->get($item->product_id);

                if (! $product || $product->status !== 'active') {
                    $problems[] = ($product?->name ?? 'A product') . ' is no longer available.';
                } elseif ($product->stock_quantity <= 0) {
                    $problems[] = "{$product->name} is out of stock.";
                } elseif ($item->quantity > $product->stock_quantity) {
                    $problems[] = "Only {$product->stock_quantity} of {$product->name} in stock.";
                } elseif ($item->quantity > CartService::MAX_PER_ITEM) {
                    $problems[] = 'You can order at most ' . CartService::MAX_PER_ITEM . " of {$product->name}.";
                }
            }

            if ($problems) {
                throw ValidationException::withMessages(['cart' => $problems]);
            }

            // 5. Work out the money in whole cents, using the prices right now
            $subtotalCents = 0;
            $lines = [];
            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $unitCents = (int) round($product->current_price * 100);
                $lineCents = $unitCents * $item->quantity;

                $subtotalCents += $lineCents;
                $lines[] = [$product, $item->quantity, $unitCents, $lineCents];
            }

            // 6. The delivery fee comes from the backend, never from the browser
            $quote = $this->delivery->quote($address->province, $subtotalCents);

            if (! $quote) {
                throw ValidationException::withMessages([
                    'address_id' => ['We do not deliver to this province yet.'],
                ]);
            }

            $feeCents = (int) round($quote['fee'] * 100);
            $totalCents = $subtotalCents + $feeCents;

            // 7. Create the order, with a copy of the delivery address
            $order = Order::create([
                'order_number'          => Order::generateNumber(),
                'user_id'               => $user->id,
                'status'                => 'pending',
                'payment_method'        => $data['payment_method'],
                'payment_status'        => 'pending',
                'subtotal'              => $subtotalCents / 100,
                'delivery_fee'          => $feeCents / 100,
                'discount_total'        => 0,
                'total'                 => $totalCents / 100,
                'shipping_name'         => $address->recipient_name,
                'shipping_phone'        => $address->phone,
                'shipping_province'     => $address->province,
                'shipping_district'     => $address->district,
                'shipping_address_line' => $address->address_line,
                'delivery_zone'         => $quote['zone'],
                'customer_note'         => $data['customer_note'] ?? null,
                'idempotency_key'       => $data['idempotency_key'],
            ]);

            // 8. Copy each product into the order and deduct its stock
            foreach ($lines as [$product, $quantity, $unitCents, $lineCents]) {
                $order->items()->create([
                    'product_id'   => $product->id,
                    'product_name' => $product->name,
                    'product_sku'  => $product->sku,
                    'unit_price'   => $unitCents / 100,
                    'quantity'     => $quantity,
                    'line_total'   => $lineCents / 100,
                ]);

                $product->decrement('stock_quantity', $quantity);
            }

            // 9. The first entry of the order's status history, and the pending payment
            $order->statusHistories()->create([
                'to_status' => 'pending',
                'note'      => 'Order placed',
            ]);

            $order->payments()->create([
                'method' => $data['payment_method'],
                'status' => 'pending',
                'amount' => $totalCents / 100,
            ]);

            // 10. The cart has become an order, so empty it
            $cart->items()->delete();

            return [$order->load('items'), true];
        });
    }
}
