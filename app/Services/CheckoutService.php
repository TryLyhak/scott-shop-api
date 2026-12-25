<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Notifications\LowStockAlert;
use App\Notifications\NewOrderForStaff;
use App\Notifications\OrderPlaced;
use App\Payments\PaymentManager;
use App\Payments\PaymentProviderException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CheckoutService
{
    public function __construct(
        private DeliveryService $delivery,
        private PaymentManager $payments,
        private CouponService $coupons,
        private FlashSaleService $flashSales,
        private LoyaltyService $loyalty,
        private NotificationService $notifications,
        private StockService $stock,
    ) {}

    // Returns [order, created]. "created" is false when this exact checkout was already processed.
    public function placeOrder(User $user, array $data): array
    {
        // Coupon guessing is checked before the transaction, so its count survives a rollback
        if (! empty($data['coupon_code'])) {
            $this->coupons->guardAgainstGuessing($user, $data['coupon_code']);
        }

        // Everything below succeeds together or is rolled back together
        return DB::transaction(function () use ($user, $data) {
            // 0. COUPON: lock the coupon row as the FIRST query. MySQL fixes what this transaction
            //    sees at its first normal read, so with the lock first every coupon use committed
            //    before it is counted, and another checkout with this coupon waits until we are done.
            if (! empty($data['coupon_code'])) {
                Coupon::where('code', CouponService::normalize($data['coupon_code']))->lockForUpdate()->first();
            }

            // 1. Lock this customer's cart: a second checkout at the same moment must wait
            $cart = Cart::where('user_id', $user->id)->lockForUpdate()->first();

            // 2. Was this exact request already processed? Then return that order.
            $existing = Order::where('user_id', $user->id)
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing) {
                return [$existing->load(['items', 'payments.refund']), false];
            }

            // 3. An online payment needs a working gateway. Check it before creating anything.
            $isOnline = in_array($data['payment_method'], config('payments.methods'), true);
            $gateway = null;

            if ($isOnline) {
                try {
                    $gateway = $this->payments->gateway($data['payment_method']);
                } catch (RuntimeException) {
                    throw ValidationException::withMessages([
                        'payment_method' => [__('shop.checkout.method_unavailable')],
                    ]);
                }
            }

            // Only one of the customer's own addresses (anyone else's gives a 404)
            $address = $user->addresses()->findOrFail($data['address_id']);

            $items = $cart ? $cart->items()->get() : collect();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['cart' => [__('shop.checkout.cart_empty')]]);
            }

            // 4. Lock the product rows (in id order, which avoids deadlocks) and read the real stock
            $products = Product::whereIn('id', $items->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // FLASH SALE: which products are in a live flash sale at this very moment.
            // The categories are needed for the shop rule (a switched-off category hides its products).
            $products->load([FlashSaleService::RELATION, 'category.parent']);

            // VARIANT: lock the variant rows too (also in id order), with their options for the snapshot
            $variants = ProductVariant::whereIn('id', $items->pluck('variant_id')->filter())
                ->orderBy('id')
                ->lockForUpdate()
                ->with('values.attribute')
                ->get()
                ->keyBy('id');

            // 5. Check every line again, and collect all the problems
            $problems = [];
            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $variant = $item->variant_id ? $variants->get($item->variant_id) : null;
                // The product name in the customer's language (name_km for Khmer, when it is filled in)
                $name = $product?->displayName() ?? __('shop.checkout.a_product');

                if (! $product || ! $product->isVisibleInShop()) {
                    $problems[] = __('shop.checkout.no_longer_available', ['name' => $name]);

                    continue;
                }

                // VARIANT: a product with variants needs a valid, active variant on every line
                if ($product->has_variants && ! $variant) {
                    $problems[] = __('shop.checkout.choose_options_again', ['name' => $name]);

                    continue;
                }

                if ($item->variant_id && (! $variant || $variant->product_id !== $product->id)) {
                    $problems[] = __('shop.checkout.no_longer_available', ['name' => $name]);

                    continue;
                }

                if ($variant) {
                    $name .= ' ('.$this->variantLabel($variant).')';

                    if (! $variant->is_active) {
                        $problems[] = __('shop.checkout.no_longer_available', ['name' => $name]);

                        continue;
                    }
                }

                // VARIANT: the variant's stock is the limit, never the product's
                $stock = $variant ? $variant->stock_quantity : $product->stock_quantity;

                if ($stock <= 0) {
                    $problems[] = __('shop.checkout.out_of_stock', ['name' => $name]);
                } elseif ($item->quantity > $stock) {
                    $problems[] = __('shop.checkout.only_in_stock', ['stock' => $stock, 'name' => $name]);
                } elseif ($item->quantity > CartService::MAX_PER_ITEM) {
                    $problems[] = __('shop.checkout.max_per_item', ['max' => CartService::MAX_PER_ITEM, 'name' => $name]);
                }
            }

            if ($problems) {
                throw ValidationException::withMessages(['cart' => $problems]);
            }

            // 6. Work out the money in whole cents, using the prices right now.
            // A flash sale that ended a second ago no longer counts: the server's clock decides.
            $subtotalCents = 0;
            $lines = [];
            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                $variant = $item->variant_id ? $variants->get($item->variant_id) : null;

                // FLASH SALE: the same price rule as the cart (variant price, sale price or flash price)
                $price = $this->flashSales->priceFor($product, $variant);
                $unitCents = $price['unit_cents'];
                $lineCents = $unitCents * $item->quantity;

                $subtotalCents += $lineCents;
                $lines[] = [$product, $variant, $item->quantity, $unitCents, $lineCents, $price['flash_sale']];
            }

            // 6b. The coupon (optional). The server works out the discount, never the browser.
            // The subtotal already uses the flash prices, so the coupon is taken from what is really paid.
            $coupon = null;
            $discountCents = 0;

            if (! empty($data['coupon_code'])) {
                $result = $this->coupons->evaluate($user, $data['coupon_code'], $subtotalCents, lock: true);
                $coupon = $result['coupon'];
                $discountCents = $result['discount_cents'];
            }

            // 6c. Loyalty points (optional). Taken AFTER the flash prices and the coupon.
            // The account row is locked, so two checkouts at once cannot spend the same points.
            $loyalty = $this->loyalty->evaluate(
                $user,
                (int) ($data['redeem_points'] ?? 0),
                $subtotalCents - $discountCents,
                lock: true,
            );
            $loyaltyCents = $loyalty['discount_cents'];

            // 7. The delivery fee comes from the backend, never from the browser.
            // Free delivery is judged on the subtotal AFTER flash prices and BEFORE the coupon,
            // so a coupon never takes free delivery away. Points do not change it either.
            $quote = $this->delivery->quote($address->province, $subtotalCents);

            if (! $quote) {
                throw ValidationException::withMessages([
                    'address_id' => [__('shop.checkout.no_delivery')],
                ]);
            }

            $feeCents = (int) round($quote['fee'] * 100);
            $totalCents = $subtotalCents - $discountCents - $loyaltyCents + $feeCents;

            // 8. Create the order, with a copy of the delivery address.
            // An online order must be paid within a time window, or it is cancelled automatically.
            $order = Order::create([
                'order_number' => Order::generateNumber(),
                'user_id' => $user->id,
                'status' => 'pending',
                'payment_method' => $data['payment_method'],
                'payment_status' => 'pending',
                'payment_expires_at' => $isOnline ? now()->addMinutes(config('payments.window_minutes')) : null,
                'subtotal' => $subtotalCents / 100,
                'delivery_fee' => $feeCents / 100,
                'discount_total' => $discountCents / 100,
                'coupon_id' => $coupon?->id,
                'coupon_code' => $coupon?->code,
                'loyalty_points_used' => $loyalty['points'],
                'loyalty_discount' => $loyaltyCents / 100,
                'total' => $totalCents / 100,
                'shipping_name' => $address->recipient_name,
                'shipping_phone' => $address->phone,
                'shipping_province' => $address->province,
                'shipping_district' => $address->district,
                'shipping_address_line' => $address->address_line,
                'delivery_zone' => $quote['zone'],
                'customer_note' => $data['customer_note'] ?? null,
                'idempotency_key' => $data['idempotency_key'],
            ]);

            // 9. Copy each product into the order and deduct its stock
            $lowStockAlerts = [];
            foreach ($lines as [$product, $variant, $quantity, $unitCents, $lineCents, $flashSale]) {
                $order->items()->create([
                    'product_id' => $product->id,
                    // VARIANT: a copy of what was bought, so later changes do not rewrite old orders
                    'variant_id' => $variant?->id,
                    'product_name' => $product->name,
                    'product_sku' => $variant ? $variant->sku : $product->sku,
                    'variant_options' => $variant ? $this->variantSnapshot($variant) : null,
                    // FLASH SALE: the campaign that gave this price (null = normal price)
                    'flash_sale_id' => $flashSale?->id,
                    'unit_price' => $unitCents / 100,
                    'quantity' => $quantity,
                    'line_total' => $lineCents / 100,
                ]);

                // VARIANT: the stock of a variant line comes from the variant
                $stockBefore = $variant ? $variant->stock_quantity : $product->stock_quantity;

                // The rows are locked above; this also writes the stock history
                $this->stock->change($product, $variant, -$quantity, 'order_placed', $order);

                // LOW STOCK: warn staff only when THIS order pushes the stock over the line
                // (it was above the threshold, now it is at or below it). An item that was
                // already low does not send the same alert again on every order.
                $stockAfter = $stockBefore - $quantity;
                $threshold = $product->low_stock_threshold;

                if ($stockBefore > $threshold && $stockAfter <= $threshold) {
                    $label = $variant ? $this->variantLabel($variant) : null;
                    $lowStockAlerts[] = new LowStockAlert($product, $label, $stockAfter);
                }
            }
            // 9b. Record the coupon use (the coupon row is locked, so the limits stay true)
            if ($coupon) {
                $this->coupons->redeem($coupon, $user, $order, $discountCents);
            }

            // 9c. Take the points from the balance (with a transaction row)
            $this->loyalty->redeem($order, $loyalty['points']);

            // 10. The first entry of the order's status history
            $order->statusHistories()->create([
                'to_status' => 'pending',
                'note' => 'Order placed',
            ]);

            // 11. The pending payment. Online payments get our own reference and the QR text.
            $payment = $order->payments()->create([
                'method' => $data['payment_method'],
                'status' => 'pending',
                'amount' => $totalCents / 100,
                'merchant_reference' => $isOnline ? $this->newMerchantReference() : null,
                'is_sandbox' => $isOnline && $gateway->isSandbox(),
                'gateway' => $isOnline ? $gateway->name() : null,
            ]);

            if ($isOnline) {
                try {
                    // Asks the provider for the QR (PayWay: a real request; simulated: a fake text)
                    $payment->update($gateway->prepare($order, $payment));
                } catch (PaymentProviderException $e) {
                    // The provider refused or is down: the whole order is rolled back, nothing is charged
                    Log::warning('Checkout: '.$e->getMessage());

                    throw ValidationException::withMessages([
                        'payment_method' => [__('shop.checkout.provider_error')],
                    ]);
                }
            }

            // 12. The cart has become an order, so empty it
            $cart->items()->delete();

            // 13. Notifications: in-app rows, saved in this same transaction
            // (if anything above fails, they are rolled back with the order)
            $user->notify(new OrderPlaced($order));
            $this->notifications->toStaffWith('orders.view', new NewOrderForStaff($order));

            foreach ($lowStockAlerts as $alert) {
                $this->notifications->toStaffWith('inventory.update', $alert);
            }

            return [$order->load(['items', 'payments.refund']), true];
        });
    }

    // "M / Black": the chosen values, for messages
    private function variantLabel(ProductVariant $variant): string
    {
        // The option values in the customer's language, e.g. "M / Black" or "M / ខ្មៅ"
        $khmer = app()->getLocale() === 'km';

        return $variant->values
            ->map(fn ($value) => $khmer && filled($value->value_km) ? $value->value_km : $value->value)
            ->implode(' / ');
    }

    // The options as they are at this moment, kept inside the order item
    private function variantSnapshot(ProductVariant $variant): array
    {
        return $variant->values->map(fn ($value) => [
            'attribute' => $value->attribute->name,
            'attribute_km' => $value->attribute->name_km,
            'value' => $value->value,
            'value_km' => $value->value_km,
        ])->values()->all();
    }

    // A unique number for one payment request, e.g. PAY-K7M2QX9TB4NV3A
    private function newMerchantReference(): string
    {
        do {
            $reference = 'PAY-'.Str::upper(Str::random(14));
        } while (Payment::where('merchant_reference', $reference)->exists());

        return $reference;
    }
}
