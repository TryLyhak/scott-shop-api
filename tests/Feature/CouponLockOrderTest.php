<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Coupon return lock order: checkout locks the COUPON row first, then the products.
// Everything that gives a coupon use back (cancel, unpaid return, refund) must lock in the
// same order: coupon row first, then products. Two transactions that lock the same rows
// in the same order can only wait for each other, never deadlock.
// This test records the SQL and checks the order of the "for update" locks.
class CouponLockOrderTest extends TestCase
{
    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coupon = Coupon::create(['code' => 'LOCK10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    }

    private function orderWithCoupon(string $method = 'cod'): Order
    {
        $order = $this->placeOrder($this->makeCustomer(), $this->makeProduct(['price' => 30, 'stock_quantity' => 9]), 1, [
            'coupon_code' => 'LOCK10',
            'payment_method' => $method,
        ]);
        $this->assertSame($this->coupon->id, $order->coupon_id);

        return $order;
    }

    /**
     * Runs the action and returns its "for update" locks in order, as table names,
     * e.g. ['orders', 'coupons', 'products'].
     *
     * @return list<string>
     */
    private function locksDuring(callable $action): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $locks = [];
        foreach ($queries as $query) {
            if (str_ends_with($query['query'], 'for update') && preg_match('/from `(\w+)`/', $query['query'], $match)) {
                $locks[] = $match[1];
            }
        }

        return $locks;
    }

    private function assertCouponBeforeProducts(array $locks): void
    {
        $coupon = array_search('coupons', $locks, true);
        $products = array_search('products', $locks, true);

        $this->assertNotFalse($coupon, 'The coupon row is never locked: '.implode(', ', $locks));
        $this->assertNotFalse($products, 'The products are never locked: '.implode(', ', $locks));
        $this->assertLessThan($products, $coupon, 'The coupon must be locked before the products: '.implode(', ', $locks));
    }

    public function test_a_customer_cancel_locks_the_coupon_before_the_products(): void
    {
        $order = $this->orderWithCoupon();

        $locks = $this->locksDuring(function () use ($order) {
            Sanctum::actingAs($order->user);
            $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertOk();
        });

        $this->assertCouponBeforeProducts($locks);
        $this->assertNotNull(CouponUsage::where('order_id', $order->id)->value('released_at'));
    }

    public function test_an_unpaid_return_locks_the_coupon_before_the_products(): void
    {
        $order = $this->orderWithCoupon();
        $staff = $this->makeStaff('store_manager');
        foreach (['confirmed', 'processing', 'ready_to_ship', 'shipped'] as $status) {
            app(OrderService::class)->changeStatus($staff, $order->id, $status, null);
        }

        $locks = $this->locksDuring(fn () => app(OrderService::class)->changeStatus($staff, $order->id, 'returned', null));

        $this->assertCouponBeforeProducts($locks);
    }

    public function test_a_full_refund_locks_the_coupon_before_the_products(): void
    {
        $order = $this->orderWithCoupon();
        $staff = $this->makeStaff('store_manager');
        foreach (['confirmed', 'processing', 'ready_to_ship', 'shipped', 'delivered'] as $status) {
            app(OrderService::class)->changeStatus($staff, $order->id, $status, null);
        }
        app(OrderService::class)->recordCodPayment($staff, $order->id, (float) $order->fresh()->total, null);

        $locks = $this->locksDuring(function () use ($order, $staff) {
            Sanctum::actingAs($staff);
            $payment = $order->payments()->firstOrFail();
            $this->postJson("/api/v1/admin/payments/{$payment->id}/refund", ['reason' => 'Broken', 'restock' => true])
                ->assertSuccessful();
        });

        $this->assertCouponBeforeProducts($locks);
    }
}
