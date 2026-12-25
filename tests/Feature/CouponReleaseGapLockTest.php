<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Services\OrderService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Coupon return deadlock, proved with TWO database connections.
// Cancelling an order WITHOUT a coupon used to run "UPDATE coupon_usages WHERE order_id = ?"
// anyway. No row matches, so MySQL (REPEATABLE READ) locks the GAP after that order id,
// and every new order id falls into that gap. A checkout that saves its coupon use then
// waits for the cancel; and when the cancel next waits for the checkout (the same customer's
// loyalty points account), MySQL sees a deadlock and kills one of them (a 500).
// After the fix the cancel touches coupon_usages only when the order used a coupon.
class CouponReleaseGapLockTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::disconnect('second');

        parent::tearDown();
    }

    public function test_cancelling_an_order_without_a_coupon_does_not_block_a_new_coupon_use(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->placeOrder($customer, $this->makeProduct());
        $coupon = Coupon::create(['code' => 'GAP10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
        $this->assertNull($order->coupon_id);

        // Connection 1 (this test's own, still inside its open transaction): the customer cancels
        app(OrderService::class)->cancelByCustomer($customer, $order->id);

        // Connection 2: the same test database, as a second customer's checkout would use it
        config(['database.connections.second' => config('database.connections.'.config('database.default'))]);
        $second = DB::connection('second');
        $this->assertSame('scott_shop_test', $second->getDatabaseName());
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        // The parent rows exist only inside connection 1's transaction, so skip the foreign
        // key checks here: this test is only about the lock on the coupon_usages index
        $second->statement('SET SESSION foreign_key_checks = 0');

        $second->beginTransaction();
        try {
            // A newer order saving its coupon use (as checkout does)
            $second->table('coupon_usages')->insert([
                'coupon_id' => $coupon->id,
                'user_id' => $customer->id,
                'order_id' => $order->id + 1000,
                'discount_amount' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            $this->fail('The new coupon use had to wait for the cancel (lock wait timeout): '.$e->getMessage());
        } finally {
            $second->rollBack(); // nothing from connection 2 stays in the database
        }

        $this->addToAssertionCount(1);
    }
}
