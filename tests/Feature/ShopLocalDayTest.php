<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Times are stored in UTC, but "a day" for people is a Phnom Penh day (UTC+7).
// 23:30 in Phnom Penh is 16:30 UTC; 00:30 the next morning is 17:30 UTC.
class ShopLocalDayTest extends TestCase
{
    public function test_the_order_number_uses_the_phnom_penh_date(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 10]);

        // 23:30 on Dec 12 in Phnom Penh
        $this->travelTo(Carbon::parse('2026-12-12 16:30:00', 'UTC'));
        $late = $this->placeOrder($customer, $product);

        // 06:00 on Dec 13 in Phnom Penh, while it is still Dec 12 in UTC
        $this->travelTo(Carbon::parse('2026-12-12 23:00:00', 'UTC'));
        $early = $this->placeOrder($customer, $product);

        $this->assertStringStartsWith('SS-20261212-', $late->order_number);
        $this->assertStringStartsWith('SS-20261213-', $early->order_number);
    }

    public function test_the_dashboard_chart_counts_orders_on_their_phnom_penh_day(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['price' => 10, 'stock_quantity' => 10]);

        // Dec 12, 23:30 Phnom Penh time
        $this->travelTo(Carbon::parse('2026-12-12 16:30:00', 'UTC'));
        $this->placeOrder($customer, $product);

        // Dec 13, 00:30 Phnom Penh time (still Dec 12 in UTC)
        $this->travelTo(Carbon::parse('2026-12-12 17:30:00', 'UTC'));
        $this->placeOrder($customer, $product, 2);

        // Seen on Dec 13 at 09:00 Phnom Penh time
        $this->travelTo(Carbon::parse('2026-12-13 02:00:00', 'UTC'));
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $days = collect($this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.last_7_days'))->keyBy('date');

        // 7 local days, ending with today in Phnom Penh
        $this->assertCount(7, $days);
        $this->assertSame('2026-12-07', $days->keys()->first());
        $this->assertSame('2026-12-13', $days->keys()->last());

        // One order on each local day (in UTC both would fall on Dec 12)
        $this->assertSame(1, $days['2026-12-12']['orders']);
        $this->assertSame(1, $days['2026-12-13']['orders']);
        // The 2-item order (Dec 13) is worth more than the 1-item order (Dec 12)
        $this->assertGreaterThan($days['2026-12-12']['sales'], $days['2026-12-13']['sales']);
    }

    public function test_an_order_just_before_the_first_local_day_is_left_out(): void
    {
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['stock_quantity' => 10]);

        // Dec 6, 23:30 Phnom Penh time: just outside the 7 days, which start on Dec 7
        $this->travelTo(Carbon::parse('2026-12-06 16:30:00', 'UTC'));
        $this->placeOrder($customer, $product);

        $this->travelTo(Carbon::parse('2026-12-13 02:00:00', 'UTC'));
        Sanctum::actingAs($this->makeStaff('super_admin'));
        $days = collect($this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.last_7_days'));

        $this->assertSame(0, $days->sum('orders'));
    }
}
