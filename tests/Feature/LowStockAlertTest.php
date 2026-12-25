<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// W3: every stock change (not only checkout) warns staff ONCE when the stock crosses
// the low-stock line (above it before, at or below it after). While the stock stays
// below the line, no new warning. When it goes back above, the next drop warns again.
class LowStockAlertTest extends TestCase
{
    private User $productManager; // has inventory.update, so receives the warnings

    protected function setUp(): void
    {
        parent::setUp();

        $this->productManager = $this->makeStaff('product_manager');
    }

    // A staff member changes the stock by hand (the admin "Adjust stock" form)
    private function adjust(Product $product, int $change): TestResponse
    {
        Sanctum::actingAs($this->makeStaff('super_admin'));

        return $this->postJson("/api/v1/admin/products/{$product->id}/stock-adjustments", [
            'change' => $change,
            'expected_quantity' => $product->fresh()->stock_quantity,
            'reason' => 'Counted the shelf',
        ]);
    }

    // A change made by the system (a return, a refund...), the way the services call it
    private function systemChange(Product $product, int $change, string $reason): void
    {
        DB::transaction(function () use ($product, $change, $reason) {
            $locked = Product::query()->lockForUpdate()->findOrFail($product->id);
            app(StockService::class)->change($locked, null, $change, $reason);
        });
    }

    /** @return list<int> the stock in each warning, highest first (rows of the same second have no fixed order) */
    private function alerts(): array
    {
        return $this->productManager->notifications()
            ->where('type', 'staff.stock.low')
            ->get()
            ->map(fn ($row) => $row->data['params']['stock'])
            ->sortDesc()
            ->values()
            ->all();
    }

    public function test_a_manual_adjustment_that_crosses_the_line_warns_once(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 8, 'low_stock_threshold' => 5]);

        $this->adjust($product, -2)->assertCreated(); // 8 -> 6: still above
        $this->assertSame([], $this->alerts());

        $this->adjust($product, -2)->assertCreated(); // 6 -> 4: crosses the line
        $this->adjust($product, -1)->assertCreated(); // 4 -> 3: already low, no new warning

        $this->assertSame([4], $this->alerts());
    }

    public function test_after_a_return_brings_the_stock_back_the_next_drop_warns_again(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 6, 'low_stock_threshold' => 5]);

        $this->adjust($product, -2)->assertCreated();            // 6 -> 4: first warning
        $this->systemChange($product, 3, 'order_returned');       // 4 -> 7: back above, no warning
        $this->systemChange($product, 2, 'refund_restock');       // 7 -> 9: still above
        $this->adjust($product, -9)->assertCreated();            // 9 -> 0: crosses again

        $this->assertSame([4, 0], $this->alerts());
    }

    public function test_an_option_that_is_deleted_sends_no_warning(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 9, 'low_stock_threshold' => 5]);

        // Its stock leaves the shop with it: nothing to restock, so nothing to warn about
        $this->systemChange($product, -9, 'variant_deleted');

        $this->assertSame([], $this->alerts());
    }

    public function test_checkout_still_warns_exactly_once(): void
    {
        $product = $this->makeProduct(['stock_quantity' => 6, 'low_stock_threshold' => 5]);

        $this->placeOrder($this->makeCustomer(), $product, 2); // 6 -> 4

        $this->assertSame([4], $this->alerts());
    }
}
